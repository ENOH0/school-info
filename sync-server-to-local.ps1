param(
    [ValidateSet('Preview', 'Import')]
    [string]$Mode = 'Preview',
    [switch]$ConfirmPull
)

$ErrorActionPreference = 'Stop'
$ProjectDir = $PSScriptRoot
$WinScp = 'C:\Program Files (x86)\WinSCP\WinSCP.com'
$SavedSession = 'school-server'
$ServerHostKey = 'ssh-ed25519 255 DDhLH0/WI2JpE0ju2U2ICQpWrK7oetvblGujkhwlVqw'
$RemoteRoot = '/opt/lampp/htdocs/school-info'
$RemoteConfig = "$RemoteRoot/api/config.php"
$RemoteUploads = "$RemoteRoot/uploads"
$RemoteRawUploads = "$RemoteRoot/raw-uploads"
$LocalPhp = 'C:\xampp8.2\php\php.exe'
$LocalConfig = 'C:\xampp8.2\htdocs\school-info\api\config.php'
$LocalBackupLib = 'C:\xampp8.2\htdocs\school-info\api\database-backup-lib.php'
$LocalUploads = 'C:\xampp8.2\htdocs\school-info\uploads'
$LocalRawUploads = 'C:\xampp8.2\htdocs\school-info\raw-uploads'
$SyncTool = Join-Path $ProjectDir 'server\api\deploy-data-sync.php'
$ConflictTool = Join-Path $ProjectDir 'sync-conflict-check.php'
$SyncState = Join-Path $ProjectDir '.sync-state.json'
$Timestamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$LocalSnapshot = Join-Path $env:TEMP "school-info-server-snapshot-$Timestamp.json"
$LocalOwnSnapshot = Join-Path $env:TEMP "school-info-local-snapshot-$Timestamp.json"
$RemoteTool = "/tmp/school-info-sync-tool-$Timestamp.php"
$RemoteSnapshot = "/tmp/school-info-server-snapshot-$Timestamp.json"
$LogDir = Join-Path $ProjectDir 'deploy-logs'

foreach ($RequiredPath in @($WinScp, $LocalPhp, $LocalConfig, $LocalBackupLib, $LocalUploads, $LocalRawUploads, $SyncTool, $ConflictTool)) {
    if (-not (Test-Path -LiteralPath $RequiredPath)) {
        throw "Required file or folder not found: $RequiredPath"
    }
}
New-Item -ItemType Directory -Force -Path $LogDir | Out-Null

function Invoke-SyncWinScp([string[]]$Commands, [string]$LogName) {
    $ScriptPath = Join-Path $env:TEMP "school-info-winscp-$LogName-$Timestamp.txt"
    $LogPath = Join-Path $LogDir "winscp-$LogName-$Timestamp.log"
    try {
        Set-Content -LiteralPath $ScriptPath -Value $Commands -Encoding UTF8
        $maxAttempts = 3
        for ($attempt = 1; $attempt -le $maxAttempts; $attempt++) {
            $attemptLog = $LogPath
            if ($attempt -gt 1) {
                $attemptLog = Join-Path $LogDir "winscp-$LogName-$Timestamp-retry$($attempt - 1).log"
            }
            & $WinScp "/script=$ScriptPath" "/log=$attemptLog" '/loglevel=0' '/nointeractiveinput'
            $exitCode = $LASTEXITCODE
            if ($exitCode -eq 0) { return }

            $log = ''
            if (Test-Path -LiteralPath $attemptLog) {
                $log = [IO.File]::ReadAllText($attemptLog)
            }
            # Retry only if SSH closed before the script began transferring files.
            $disconnectedBeforeSession = $log -match 'Script: Server unexpectedly closed network connection' -and
                $log -notmatch 'Script: Session started\.'
            if (-not $disconnectedBeforeSession -or $attempt -eq $maxAttempts) {
                throw "WinSCP failed with exit code $exitCode. See log: $attemptLog"
            }

            Write-Warning "SSH connection closed before transfer. Retrying ($attempt of $($maxAttempts - 1))."
            Start-Sleep -Seconds (3 * $attempt)
        }
    }
    finally {
        Remove-Item -LiteralPath $ScriptPath -Force -ErrorAction SilentlyContinue
    }
}

Write-Host ''
Write-Host '============================================================' -ForegroundColor Cyan
Write-Host '  SERVER -> LOCAL DATA SYNC' -ForegroundColor Cyan
Write-Host '============================================================' -ForegroundColor Cyan
Write-Host "Mode: $Mode"
Write-Host 'Server data will never be changed by this script.' -ForegroundColor Green
Write-Host ''

try {
    $FetchCommands = @(
        'option batch abort'
        'option confirm off'
        "open `"$SavedSession`" -hostkey=`"$ServerHostKey`""
        "put `"$SyncTool`" `"$RemoteTool`""
        "call env SCHOOL_INFO_CONFIG=`"$RemoteConfig`" /opt/lampp/bin/php -d memory_limit=-1 -d max_execution_time=0 `"$RemoteTool`" export `"$RemoteSnapshot`""
        "get `"$RemoteSnapshot`" `"$LocalSnapshot`""
        "synchronize local `"$LocalUploads`" `"$RemoteUploads`" -criteria=size -transfer=binary -preview"
        "synchronize local `"$LocalRawUploads`" `"$RemoteRawUploads`" -criteria=size -transfer=binary -preview"
        "call rm -f `"$RemoteTool`" `"$RemoteSnapshot`""
        'exit'
    )
    Invoke-SyncWinScp $FetchCommands 'pull-preview'

    $PreviousConfig = $env:SCHOOL_INFO_CONFIG
    try {
        $env:SCHOOL_INFO_CONFIG = $LocalConfig
        & $LocalPhp $SyncTool export $LocalOwnSnapshot
        if ($LASTEXITCODE -ne 0) { throw "Local snapshot export failed with exit code $LASTEXITCODE" }
    }
    finally { $env:SCHOOL_INFO_CONFIG = $PreviousConfig }

    & $LocalPhp $ConflictTool check $LocalOwnSnapshot $LocalSnapshot $SyncState
    $ConflictExit = $LASTEXITCODE
    if ($ConflictExit -eq 3) {
        & $LocalPhp $ConflictTool save $LocalOwnSnapshot $LocalSnapshot $SyncState
        if ($LASTEXITCODE -ne 0) { throw 'Cannot initialize sync baseline.' }
        Write-Host 'Created the first sync baseline. Future edits on both sides will be detected.' -ForegroundColor Yellow
    } elseif ($ConflictExit -eq 4) {
        if ($Mode -eq 'Import') { throw 'Sync stopped: Local and Server both changed the same item. Review the conflict list above.' }
        Write-Host 'Preview found conflicts. Import will stop until they are resolved.' -ForegroundColor Red
    } elseif ($ConflictExit -ne 0) {
        throw "Conflict check failed with exit code $ConflictExit"
    }

    $PreviousConfig = $env:SCHOOL_INFO_CONFIG
    try {
        $env:SCHOOL_INFO_CONFIG = $LocalConfig
        & $LocalPhp $SyncTool compare $LocalSnapshot
        if ($LASTEXITCODE -ne 0) { throw "Server/local comparison failed with exit code $LASTEXITCODE" }
    }
    finally {
        $env:SCHOOL_INFO_CONFIG = $PreviousConfig
    }

    if ($Mode -eq 'Preview') {
        Write-Host ''
        Write-Host 'Preview completed. Local database and files were not changed.' -ForegroundColor Green
        exit 0
    }

    Write-Host ''
    Write-Host 'This will back up Local, download server files, and merge only changed content into Local.' -ForegroundColor Yellow
    Write-Host 'Files and records are preserved; a newer deleted topic will move to topic trash.' -ForegroundColor Yellow
    $Confirmation = if ($ConfirmPull) { 'PULL' } else { Read-Host 'Type PULL to continue' }
    if ($Confirmation -cne 'PULL') {
        Write-Host 'Cancelled. Local data was not changed.' -ForegroundColor Yellow
        exit 0
    }

    $BackupPhpCode = @'
require 'C:/xampp8.2/htdocs/school-info/api/config.php';
require 'C:/xampp8.2/htdocs/school-info/api/database-backup-lib.php';
$n=save_automatic_backup();
echo 'LOCAL_BACKUP='.$n.PHP_EOL;
'@
    & $LocalPhp -d memory_limit=-1 -d max_execution_time=0 -r $BackupPhpCode
    if ($LASTEXITCODE -ne 0) { throw "Local backup failed with exit code $LASTEXITCODE" }

    $ImageCommands = @(
        'option batch abort'
        'option confirm off'
        "open `"$SavedSession`" -hostkey=`"$ServerHostKey`""
        "synchronize local `"$LocalUploads`" `"$RemoteUploads`" -criteria=size -transfer=binary"
        "synchronize local `"$LocalRawUploads`" `"$RemoteRawUploads`" -criteria=size -transfer=binary"
        'exit'
    )
    Invoke-SyncWinScp $ImageCommands 'pull-images'

    $PreviousConfig = $env:SCHOOL_INFO_CONFIG
    $PreviousUploads = $env:SCHOOL_INFO_UPLOADS_DIR
    $PreviousRawUploads = $env:SCHOOL_INFO_RAW_UPLOADS_DIR
    try {
        $env:SCHOOL_INFO_CONFIG = $LocalConfig
        $env:SCHOOL_INFO_UPLOADS_DIR = $LocalUploads
        $env:SCHOOL_INFO_RAW_UPLOADS_DIR = $LocalRawUploads
        & $LocalPhp $SyncTool import $LocalSnapshot
        if ($LASTEXITCODE -ne 0) { throw "Server data import failed with exit code $LASTEXITCODE" }
    }
    finally {
        $env:SCHOOL_INFO_CONFIG = $PreviousConfig
        $env:SCHOOL_INFO_UPLOADS_DIR = $PreviousUploads
        $env:SCHOOL_INFO_RAW_UPLOADS_DIR = $PreviousRawUploads
    }

    $PreviousConfig = $env:SCHOOL_INFO_CONFIG
    try {
        $env:SCHOOL_INFO_CONFIG = $LocalConfig
        & $LocalPhp $SyncTool export $LocalOwnSnapshot
        if ($LASTEXITCODE -ne 0) { throw 'Cannot export Local snapshot after import.' }
    }
    finally { $env:SCHOOL_INFO_CONFIG = $PreviousConfig }
    & $LocalPhp $ConflictTool save $LocalOwnSnapshot $LocalSnapshot $SyncState
    if ($LASTEXITCODE -ne 0) { throw 'Cannot update sync baseline after import.' }

    Write-Host ''
    Write-Host 'Changed Server content and files were merged into Local successfully.' -ForegroundColor Green
    Write-Host 'Server data was not changed.' -ForegroundColor Green
}
finally {
    Remove-Item -LiteralPath $LocalSnapshot -Force -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath $LocalOwnSnapshot -Force -ErrorAction SilentlyContinue
}

