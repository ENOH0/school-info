<?php

// เครื่องมือสำหรับ Deploy เท่านั้น: เรียกได้จาก PHP CLI ไม่เปิดให้เรียกผ่านเว็บ
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$configPath = getenv('SCHOOL_INFO_CONFIG');
require $configPath !== false && $configPath !== '' ? $configPath : __DIR__ . '/config.php';

function sync_fail($message, $code = 2)
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

function sync_write_json($path, $payload)
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($path, $json, LOCK_EX) === false) {
        throw new RuntimeException('สร้างไฟล์ข้อมูล Local สำหรับ Deploy ไม่สำเร็จ');
    }
}

function sync_has_column($table, $column)
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (!array_key_exists($key, $cache)) {
        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema=DATABASE() AND table_name=? AND column_name=?'
        );
        $stmt->execute([$table, $column]);
        $cache[$key] = (int)$stmt->fetchColumn() > 0;
    }
    return $cache[$key];
}

function export_local_records($path)
{
    $topicTime = sync_has_column('topics', 'updated_at')
        ? 't.updated_at, t.deleted_at'
        : "'2000-01-01 00:00:00' AS updated_at, NULL AS deleted_at";
    $topics = db()->query(
        'SELECT t.id AS topic_id, d.code AS department_code, t.chapter, t.title, t.kind,
                t.frequency, t.columns_json, t.chart_json, t.sort_order, ' . $topicTime . '
         FROM topics t INNER JOIN departments d ON d.id=t.department_id
         ORDER BY t.id'
    )->fetchAll();

    $termUpdated = sync_has_column('terms', 'updated_at')
        ? 'updated_at' : "'2000-01-01 00:00:00' AS updated_at";
    $termDeleted = sync_has_column('terms', 'deleted_at') ? 'deleted_at' : 'NULL AS deleted_at';
    $termTime = $termUpdated . ', ' . $termDeleted;
    $terms = db()->query(
        'SELECT academic_year, term, is_current, is_published, published_at, ' . $termTime . '
         FROM terms ORDER BY academic_year, term'
    )->fetchAll();

    $recordDeleted = sync_has_column('records', 'deleted_at') ? 'r.deleted_at' : 'NULL AS deleted_at';
    $sql = 'SELECT t.id AS topic_id, d.code AS department_code, t.title AS topic_title,
                   r.academic_year, r.term, r.data_json, r.updated_at, ' . $recordDeleted . ',
                   u.username AS updated_by_username
            FROM records r
            INNER JOIN topics t ON t.id = r.topic_id
            INNER JOIN departments d ON d.id = t.department_id
            LEFT JOIN users u ON u.id = r.updated_by
            ORDER BY d.code, t.title, r.academic_year, r.term';
    $rows = db()->query($sql)->fetchAll();
    if (count($rows) > 20000) {
        throw new RuntimeException('ข้อมูล Local มีมากเกินขอบเขตการ Deploy (20,000 รายการ)');
    }

    $rawPurged = sync_has_column('raw_documents', 'purged_at') ? 'rd.purged_at' : 'NULL AS purged_at';
    $rawSql = 'SELECT d.code AS department_code, rd.academic_year, rd.original_name,
                      rd.stored_name, rd.mime_type, rd.file_size, rd.description,
                      rd.sender_name, uploader.username AS uploaded_by_username,
                      rd.uploaded_at, rd.updated_at, rd.deleted_at, ' . $rawPurged . ',
                      deleter.username AS deleted_by_username
               FROM raw_documents rd
               INNER JOIN departments d ON d.id=rd.department_id
               INNER JOIN users uploader ON uploader.id=rd.uploaded_by
               LEFT JOIN users deleter ON deleter.id=rd.deleted_by
               ORDER BY rd.academic_year, d.code, rd.id';
    $rawDocuments = db()->query($rawSql)->fetchAll();
    if (count($rawDocuments) > 20000) {
        throw new RuntimeException('ข้อมูลดิบมีมากเกินขอบเขตการซิงก์ (20,000 รายการ)');
    }

    // ข้อมูลรุ่นเก่าอาจถูกลบไฟล์จริงออกจากถังขยะก่อนมีคอลัมน์ purged_at
    // ส่งออกเป็น tombstone ลบถาวรเพื่อให้เครื่องปลายทางไม่พยายามคัดลอกไฟล์ที่ไม่มีแล้ว
    $missingTrashFiles = 0;
    $rawDir = sync_raw_uploads_dir();
    foreach ($rawDocuments as &$rawDocument) {
        if (($rawDocument['deleted_at'] ?? null) !== null
            && ($rawDocument['purged_at'] ?? null) === null
            && !is_file($rawDir . DIRECTORY_SEPARATOR . (string) $rawDocument['stored_name'])) {
            $rawDocument['purged_at'] = $rawDocument['deleted_at'];
            $missingTrashFiles++;
        }
    }
    unset($rawDocument);

    sync_write_json($path, [
        'format' => 'school-info-local-record-sync',
        'version' => 4,
        'generated_at' => date(DATE_ATOM),
        'topics' => $topics,
        'terms' => $terms,
        'records' => $rows,
        'raw_documents' => $rawDocuments,
    ]);
    echo 'LOCAL_SYNC_EXPORT topics=' . count($topics) . ' terms=' . count($terms)
        . ' records=' . count($rows)
        . ' raw_documents=' . count($rawDocuments) . ' file=' . $path . PHP_EOL;
    if ($missingTrashFiles > 0) {
        echo 'RAW_SYNC_MISSING_TRASH_AS_PURGED=' . $missingTrashFiles . PHP_EOL;
    }
}

function read_sync_payload($path)
{
    if (!is_file($path) || filesize($path) > 100 * 1024 * 1024) {
        throw new RuntimeException('ไม่พบไฟล์ข้อมูล Local หรือไฟล์มีขนาดเกิน 100 MB');
    }
    $payload = json_decode((string) file_get_contents($path), true);
    if (!is_array($payload)
        || ($payload['format'] ?? '') !== 'school-info-local-record-sync'
        || !in_array((int) ($payload['version'] ?? 0), [1, 2, 3, 4], true)
        || !isset($payload['records'])
        || !is_array($payload['records'])
        || count($payload['records']) > 20000) {
        throw new RuntimeException('รูปแบบไฟล์ข้อมูล Local ไม่ถูกต้อง');
    }
    if ((int) $payload['version'] === 1) $payload['raw_documents'] = [];
    if ((int) $payload['version'] < 3) {
        $payload['topics'] = [];
        $payload['terms'] = [];
    }
    if ((int)$payload['version'] < 4) {
        foreach ($payload['terms'] as &$row) $row['deleted_at'] = null;
        unset($row);
        foreach ($payload['records'] as &$row) $row['deleted_at'] = null;
        unset($row);
        foreach ($payload['raw_documents'] as &$row) $row['purged_at'] = null;
        unset($row);
    }
    if (!isset($payload['topics']) || !is_array($payload['topics']) || count($payload['topics']) > 5000) {
        throw new RuntimeException('รายการหัวข้อในไฟล์ซิงก์ไม่ถูกต้อง');
    }
    if (!isset($payload['terms']) || !is_array($payload['terms']) || count($payload['terms']) > 1000) {
        throw new RuntimeException('รายการเล่มในไฟล์ซิงก์ไม่ถูกต้อง');
    }
    if (!isset($payload['raw_documents']) || !is_array($payload['raw_documents']) || count($payload['raw_documents']) > 20000) {
        throw new RuntimeException('รายการข้อมูลดิบในไฟล์ซิงก์ไม่ถูกต้อง');
    }
    return $payload;
}

function validate_record_row($row)
{
    if (!is_array($row)) {
        throw new RuntimeException('รายการข้อมูล Local ไม่ถูกต้อง');
    }
    $localTopicId = (int) ($row['topic_id'] ?? 0);
    $departmentCode = (string) ($row['department_code'] ?? '');
    $topicTitle = trim((string) ($row['topic_title'] ?? ''));
    $year = (int) ($row['academic_year'] ?? 0);
    $term = (int) ($row['term'] ?? -1);
    $dataJson = (string) ($row['data_json'] ?? '');
    $updatedAt = (string) ($row['updated_at'] ?? '');
    $deletedAt = $row['deleted_at'] ?? null;
    if ($localTopicId <= 0
        || !preg_match('/^[a-z0-9_-]{1,20}$/', $departmentCode)
        || $topicTitle === '' || strlen($topicTitle) > 600
        || $year < 2400 || $year > 3000 || $term !== 0
        || strlen($dataJson) > 16 * 1024 * 1024
        || json_decode($dataJson, true) === null && json_last_error() !== JSON_ERROR_NONE
        || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $updatedAt)
        || ($deletedAt !== null && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$deletedAt))) {
        throw new RuntimeException('พบรายการข้อมูล Local ที่ไม่ผ่านการตรวจสอบ');
    }
    return [$localTopicId, $departmentCode, $topicTitle, $year, $term, $dataJson, $updatedAt, $deletedAt];
}

function record_signature($row)
{
    return hash('sha256', (string)($row['data_json'] ?? '') . '|' . (string)($row['deleted_at'] ?? ''));
}

function verify_record_images($dataJson)
{
    $configuredDir = getenv('SCHOOL_INFO_UPLOADS_DIR');
    $uploadsDir = $configuredDir !== false && $configuredDir !== ''
        ? rtrim($configuredDir, '/\\')
        : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';
    $data = json_decode($dataJson, true);
    $images = isset($data['images']) && is_array($data['images']) ? $data['images'] : [];
    foreach ($images as $image) {
        $file = basename((string) ($image['file'] ?? ''));
        if (!preg_match('/^[a-f0-9]{32}\.(jpg|png)$/', $file)
            || !is_file($uploadsDir . DIRECTORY_SEPARATOR . $file)) {
            throw new RuntimeException('ไม่พบรูปประกอบบนเซิร์ฟเวอร์: ' . $file);
        }
    }
}

function validate_topic_row($row)
{
    if (!is_array($row)) throw new RuntimeException('รายการหัวข้อไม่ถูกต้อง');
    $id = (int)($row['topic_id'] ?? 0);
    $department = (string)($row['department_code'] ?? '');
    $chapter = (int)($row['chapter'] ?? -1);
    $title = trim((string)($row['title'] ?? ''));
    $kind = (string)($row['kind'] ?? '');
    $frequency = (string)($row['frequency'] ?? '');
    $sort = (int)($row['sort_order'] ?? -1);
    $updatedAt = (string)($row['updated_at'] ?? '');
    $deletedAt = $row['deleted_at'] ?? null;
    $deletedAt = $row['deleted_at'] ?? null;
    foreach (['columns_json', 'chart_json'] as $field) {
        if (($row[$field] ?? null) !== null
            && (json_decode((string)$row[$field], true) === null && json_last_error() !== JSON_ERROR_NONE)) {
            throw new RuntimeException('JSON ของหัวข้อไม่ถูกต้อง: ' . $title);
        }
    }
    if ($id <= 0 || !preg_match('/^[a-z0-9_-]{1,20}$/', $department)
        || $chapter < 0 || $chapter > 10 || $title === '' || strlen($title) > 600
        || !in_array($kind, ['table', 'text'], true)
        || !in_array($frequency, ['term', 'year'], true) || $sort < 0
        || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $updatedAt)
        || ($deletedAt !== null && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$deletedAt))) {
        throw new RuntimeException('พบหัวข้อที่ไม่ผ่านการตรวจสอบ: ' . $title);
    }
    return [$id, $department, $chapter, $title, $kind, $frequency, $sort, $updatedAt, $deletedAt];
}

function topic_signature($row)
{
    $keys = ['department_code', 'chapter', 'title', 'kind', 'frequency', 'columns_json',
        'chart_json', 'sort_order', 'deleted_at'];
    $out = [];
    foreach ($keys as $key) $out[$key] = $row[$key] ?? null;
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function validate_term_row($row)
{
    if (!is_array($row)) throw new RuntimeException('รายการเล่มไม่ถูกต้อง');
    $year = (int)($row['academic_year'] ?? 0);
    $term = (int)($row['term'] ?? -1);
    $current = (int)($row['is_current'] ?? -1);
    $published = (int)($row['is_published'] ?? -1);
    $publishedAt = $row['published_at'] ?? null;
    $updatedAt = (string)($row['updated_at'] ?? '');
    $deletedAt = $row['deleted_at'] ?? null;
    if ($year < 2400 || $year > 3000 || $term !== 0
        || !in_array($current, [0, 1], true) || !in_array($published, [0, 1], true)
        || ($publishedAt !== null && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$publishedAt))
        || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $updatedAt)
        || ($deletedAt !== null && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$deletedAt))) {
        throw new RuntimeException('พบข้อมูลเล่มที่ไม่ผ่านการตรวจสอบ: ' . $year);
    }
    return [$year, $term, $current, $published, $publishedAt, $updatedAt, $deletedAt];
}

function term_signature($row)
{
    return json_encode([
        'is_current' => (int)($row['is_current'] ?? 0),
        'is_published' => (int)($row['is_published'] ?? 0),
        'published_at' => $row['published_at'] ?? null,
        'deleted_at' => $row['deleted_at'] ?? null,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function sync_raw_uploads_dir()
{
    $configuredDir = getenv('SCHOOL_INFO_RAW_UPLOADS_DIR');
    return $configuredDir !== false && $configuredDir !== ''
        ? rtrim($configuredDir, '/\\')
        : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'raw-uploads';
}

function validate_raw_document_row($row, $requireFile = true)
{
    if (!is_array($row)) throw new RuntimeException('รายการข้อมูลดิบไม่ถูกต้อง');
    $departmentCode = (string) ($row['department_code'] ?? '');
    $year = (int) ($row['academic_year'] ?? 0);
    $originalName = trim((string) ($row['original_name'] ?? ''));
    $storedName = (string) ($row['stored_name'] ?? '');
    $mimeType = (string) ($row['mime_type'] ?? '');
    $fileSize = (int) ($row['file_size'] ?? 0);
    $uploadedBy = (string) ($row['uploaded_by_username'] ?? '');
    $uploadedAt = (string) ($row['uploaded_at'] ?? '');
    $updatedAt = (string) ($row['updated_at'] ?? '');
    $purgedAt = $row['purged_at'] ?? null;
    if (!preg_match('/^[a-z0-9_-]{1,20}$/', $departmentCode)
        || $year < 2400 || $year > 3000
        || $originalName === '' || strlen($originalName) > 1000
        || !preg_match('/^[a-f0-9]{40}\.(pdf|doc|docx|xls|xlsx)$/', $storedName)
        || $mimeType === '' || strlen($mimeType) > 150
        || $fileSize <= 0 || $fileSize > 1024 * 1024 * 1024
        || $uploadedBy === '' || strlen($uploadedBy) > 50
        || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $uploadedAt)
        || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $updatedAt)
        || (($row['deleted_at'] ?? null) !== null
            && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $row['deleted_at']))
        || ($purgedAt !== null && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)$purgedAt))) {
        throw new RuntimeException('พบข้อมูลดิบที่ไม่ผ่านการตรวจสอบ: ' . $originalName);
    }
    if ($requireFile && $purgedAt === null && !is_file(sync_raw_uploads_dir() . DIRECTORY_SEPARATOR . $storedName)) {
        throw new RuntimeException('ไม่พบไฟล์ข้อมูลดิบ: ' . $storedName);
    }
    return [$departmentCode, $year, $originalName, $storedName, $mimeType, $fileSize, $uploadedBy, $updatedAt];
}

function raw_document_signature($row)
{
    $keys = ['department_code', 'academic_year', 'original_name', 'stored_name', 'mime_type',
        'file_size', 'description', 'sender_name', 'uploaded_by_username', 'uploaded_at',
        'updated_at', 'deleted_at', 'deleted_by_username', 'purged_at'];
    $out = [];
    foreach ($keys as $key) $out[$key] = $row[$key] ?? null;
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function compare_incoming_records($path)
{
    $payload = read_sync_payload($path);
    $pdo = db();
    $topicStmt = $pdo->prepare(
        'SELECT t.id FROM topics t INNER JOIN departments d ON d.id=t.department_id
         WHERE d.code=? AND t.title=? ORDER BY t.id'
    );
    $topicIdStmt = $pdo->prepare(
        'SELECT t.id FROM topics t INNER JOIN departments d ON d.id=t.department_id
         WHERE t.id=? LIMIT 1'
    );
    $findStmt = $pdo->prepare(
        'SELECT data_json, updated_by, updated_at, deleted_at FROM records WHERE topic_id=? AND academic_year=? AND term=? LIMIT 1'
    );
    $stats = ['insert' => 0, 'update' => 0, 'unchanged' => 0, 'target_newer' => 0];
    $details = [];

    $topicFind = $pdo->prepare(
        'SELECT t.id AS topic_id, d.code AS department_code, t.chapter, t.title, t.kind,
                t.frequency, t.columns_json, t.chart_json, t.sort_order, t.updated_at, t.deleted_at
         FROM topics t INNER JOIN departments d ON d.id=t.department_id WHERE t.id=? LIMIT 1'
    );
    $topicStats = ['insert' => 0, 'update' => 0, 'unchanged' => 0, 'target_newer' => 0];
    foreach ($payload['topics'] as $row) {
        [$id, , , $title, , , , $updatedAt, $deletedAt] = validate_topic_row($row);
        $topicFind->execute([$id]);
        $current = $topicFind->fetch();
        if (!$current) {
            $topicStats['insert']++;
            if (count($details) < 30) $details[] = '[เพิ่มหัวข้อ] ' . $title;
        } elseif (topic_signature($current) === topic_signature($row)) {
            $topicStats['unchanged']++;
        } elseif ((string)$current['updated_at'] > $updatedAt) {
            $topicStats['target_newer']++;
            if (count($details) < 30) $details[] = '[เก็บหัวข้อฝั่งปลายทางที่ใหม่กว่า] ' . $title;
        } else {
            $topicStats['update']++;
            $verb = $deletedAt === null ? 'แก้หัวข้อ/ลำดับ' : 'ย้ายหัวข้อเข้าถังขยะ';
            if (count($details) < 30) $details[] = '[' . $verb . '] ' . $title;
        }
    }

    $termFind = $pdo->prepare(
        'SELECT academic_year, term, is_current, is_published, published_at, updated_at, deleted_at
         FROM terms WHERE academic_year=? AND term=? LIMIT 1'
    );
    $termStats = ['insert' => 0, 'update' => 0, 'unchanged' => 0, 'target_newer' => 0];
    foreach ($payload['terms'] as $row) {
        [$year, $term, , $published, , $updatedAt, $deletedAt] = validate_term_row($row);
        $termFind->execute([$year, $term]);
        $current = $termFind->fetch();
        if (!$current) {
            $termStats['insert']++;
            if (count($details) < 30) $details[] = '[เพิ่มเล่ม] ' . $year;
        } elseif (term_signature($current) === term_signature($row)) {
            $termStats['unchanged']++;
        } elseif ((string)$current['updated_at'] > $updatedAt) {
            $termStats['target_newer']++;
            if (count($details) < 30) $details[] = '[เก็บสถานะเล่มฝั่งปลายทางที่ใหม่กว่า] ' . $year;
        } else {
            $termStats['update']++;
            if (count($details) < 30) $details[] = '[' . ($deletedAt ? 'ลบเล่ม' : 'แก้สถานะเล่ม') . '] ' . $year . ($published ? ' · เผยแพร่' : ' · ยังไม่เผยแพร่');
        }
    }

    foreach ($payload['records'] as $row) {
        [$incomingTopicId, $departmentCode, $topicTitle, $year, $term, $dataJson, $updatedAt, $deletedAt] = validate_record_row($row);
        $topicIdStmt->execute([$incomingTopicId]);
        $topicId = $topicIdStmt->fetchColumn();
        if ($topicId === false) {
            $topicStmt->execute([$departmentCode, $topicTitle]);
            $topicIds = $topicStmt->fetchAll(PDO::FETCH_COLUMN);
            if (count($topicIds) !== 1) {
                throw new RuntimeException('จับคู่หัวข้อในฐานปลายทางไม่ได้หรือหัวข้อซ้ำ: ' . $topicTitle);
            }
            $topicId = $topicIds[0];
        }
        $findStmt->execute([(int) $topicId, $year, $term]);
        $current = $findStmt->fetch();
        if (!$current) {
            $stats['insert']++;
            if (count($details) < 30) $details[] = '[เพิ่ม] ' . $year . ' · ' . $topicTitle;
        } elseif (record_signature($current) === record_signature($row)) {
            $stats['unchanged']++;
        } elseif ($current['updated_by'] !== null && (string) $current['updated_at'] >= $updatedAt) {
            $stats['target_newer']++;
            if (count($details) < 30) $details[] = '[เก็บข้อมูล Local ที่ใหม่กว่า] ' . $year . ' · ' . $topicTitle;
        } else {
            $stats['update']++;
            if (count($details) < 30) $details[] = '[' . ($deletedAt ? 'ลบข้อมูล' : 'อัปเดตข้อมูล') . '] ' . $year . ' · ' . $topicTitle;
        }
    }

    $rawFindStmt = $pdo->prepare(
        'SELECT d.code AS department_code, rd.academic_year, rd.original_name, rd.stored_name,
                rd.mime_type, rd.file_size, rd.description, rd.sender_name,
                uploader.username AS uploaded_by_username, rd.uploaded_at, rd.updated_at,
                rd.deleted_at, deleter.username AS deleted_by_username, rd.purged_at
         FROM raw_documents rd
         INNER JOIN departments d ON d.id=rd.department_id
         INNER JOIN users uploader ON uploader.id=rd.uploaded_by
         LEFT JOIN users deleter ON deleter.id=rd.deleted_by
         WHERE rd.stored_name=? LIMIT 1'
    );
    $rawStats = ['insert' => 0, 'update' => 0, 'unchanged' => 0, 'target_newer' => 0];
    foreach ($payload['raw_documents'] as $row) {
        [, $year, $originalName, $storedName, , , , $updatedAt] = validate_raw_document_row($row, false);
        $rawFindStmt->execute([$storedName]);
        $current = $rawFindStmt->fetch();
        if (!$current) {
            $rawStats['insert']++;
            if (count($details) < 30) $details[] = '[เพิ่มข้อมูลดิบ] ' . $year . ' · ' . $originalName;
        } elseif (raw_document_signature($current) === raw_document_signature($row)) {
            $rawStats['unchanged']++;
        } elseif ((string) $current['updated_at'] >= $updatedAt) {
            $rawStats['target_newer']++;
            if (count($details) < 30) $details[] = '[เก็บข้อมูลดิบ Local ที่ใหม่กว่า] ' . $year . ' · ' . $originalName;
        } else {
            $rawStats['update']++;
            if (count($details) < 30) $details[] = '[อัปเดตข้อมูลดิบจาก Server] ' . $year . ' · ' . $originalName;
        }
    }

    echo 'TOPIC_COMPARE insert=' . $topicStats['insert']
        . ' update=' . $topicStats['update']
        . ' unchanged=' . $topicStats['unchanged']
        . ' target_newer=' . $topicStats['target_newer'] . PHP_EOL;
    echo 'TERM_COMPARE insert=' . $termStats['insert']
        . ' update=' . $termStats['update']
        . ' unchanged=' . $termStats['unchanged']
        . ' target_newer=' . $termStats['target_newer'] . PHP_EOL;
    echo 'SYNC_COMPARE insert=' . $stats['insert']
        . ' update=' . $stats['update']
        . ' unchanged=' . $stats['unchanged']
        . ' target_newer=' . $stats['target_newer'] . PHP_EOL;
    echo 'RAW_COMPARE insert=' . $rawStats['insert']
        . ' update=' . $rawStats['update']
        . ' unchanged=' . $rawStats['unchanged']
        . ' target_newer=' . $rawStats['target_newer'] . PHP_EOL;
    foreach ($details as $detail) echo $detail . PHP_EOL;
    if (count($details) >= 30) echo '...แสดงรายละเอียดสูงสุด 30 รายการ' . PHP_EOL;
}

function import_local_records($path)
{
    $payload = read_sync_payload($path);
    $pdo = db();
    $topicStmt = $pdo->prepare(
        'SELECT t.id FROM topics t INNER JOIN departments d ON d.id=t.department_id
         WHERE d.code=? AND t.title=? ORDER BY t.id'
    );
    $topicIdStmt = $pdo->prepare(
        'SELECT t.id FROM topics t INNER JOIN departments d ON d.id=t.department_id
         WHERE t.id=? LIMIT 1'
    );
    $userStmt = $pdo->prepare('SELECT id FROM users WHERE username=? LIMIT 1');
    $departmentUserStmt = $pdo->prepare(
        "SELECT id FROM users
         WHERE is_active=1 AND department_id=?
         ORDER BY CASE WHEN role='editor' THEN 0 ELSE 1 END, id
         LIMIT 1"
    );
    $adminUserStmt = $pdo->prepare(
        "SELECT id FROM users WHERE is_active=1 AND role='admin' ORDER BY id LIMIT 1"
    );
    $findStmt = $pdo->prepare(
        'SELECT id, data_json, updated_by, updated_at, deleted_at FROM records WHERE topic_id=? AND academic_year=? AND term=? LIMIT 1'
    );
    $insertStmt = $pdo->prepare(
        'INSERT INTO records(topic_id,academic_year,term,data_json,updated_by,updated_at,deleted_at) VALUES(?,?,?,?,?,?,?)'
    );
    $updateStmt = $pdo->prepare(
        'UPDATE records SET data_json=?,updated_by=?,updated_at=?,deleted_at=? WHERE id=?'
    );
    $termStmt = $pdo->prepare(
        'INSERT INTO terms(academic_year,term,is_current,is_published,published_at)
         VALUES(?,0,0,0,NULL) ON DUPLICATE KEY UPDATE academic_year=VALUES(academic_year)'
    );
    $departmentStmt = $pdo->prepare('SELECT id FROM departments WHERE code=? LIMIT 1');
    $syncTopicFindStmt = $pdo->prepare(
        'SELECT t.id AS topic_id, d.code AS department_code, t.chapter, t.title, t.kind,
                t.frequency, t.columns_json, t.chart_json, t.sort_order, t.updated_at, t.deleted_at
         FROM topics t INNER JOIN departments d ON d.id=t.department_id WHERE t.id=? LIMIT 1'
    );
    $syncTopicInsertStmt = $pdo->prepare(
        'INSERT INTO topics(id,department_id,chapter,title,kind,frequency,columns_json,chart_json,sort_order,updated_at,deleted_at)
         VALUES(?,?,?,?,?,?,?,?,?,?,?)'
    );
    $syncTopicUpdateStmt = $pdo->prepare(
        'UPDATE topics SET department_id=?,chapter=?,title=?,kind=?,frequency=?,columns_json=?,chart_json=?,
         sort_order=?,updated_at=?,deleted_at=? WHERE id=?'
    );
    $syncTermFindStmt = $pdo->prepare(
        'SELECT academic_year,term,is_current,is_published,published_at,updated_at,deleted_at
         FROM terms WHERE academic_year=? AND term=? LIMIT 1'
    );
    $syncTermInsertStmt = $pdo->prepare(
        'INSERT INTO terms(academic_year,term,is_current,is_published,published_at,updated_at,deleted_at) VALUES(?,?,?,?,?,?,?)'
    );
    $syncTermUpdateStmt = $pdo->prepare(
        'UPDATE terms SET is_current=?,is_published=?,published_at=?,updated_at=?,deleted_at=? WHERE academic_year=? AND term=?'
    );
    $rawFindStmt = $pdo->prepare(
        'SELECT rd.id, d.code AS department_code, rd.academic_year, rd.original_name, rd.stored_name,
                rd.mime_type, rd.file_size, rd.description, rd.sender_name,
                uploader.username AS uploaded_by_username, rd.uploaded_at, rd.updated_at,
                rd.deleted_at, deleter.username AS deleted_by_username, rd.purged_at
         FROM raw_documents rd
         INNER JOIN departments d ON d.id=rd.department_id
         INNER JOIN users uploader ON uploader.id=rd.uploaded_by
         LEFT JOIN users deleter ON deleter.id=rd.deleted_by
         WHERE rd.stored_name=? LIMIT 1'
    );
    $rawInsertStmt = $pdo->prepare(
        'INSERT INTO raw_documents(department_id,academic_year,original_name,stored_name,mime_type,file_size,
         description,sender_name,uploaded_by,uploaded_at,updated_at,deleted_at,deleted_by,purged_at)
         VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $rawUpdateStmt = $pdo->prepare(
        'UPDATE raw_documents SET department_id=?,academic_year=?,original_name=?,mime_type=?,file_size=?,
         description=?,sender_name=?,uploaded_by=?,uploaded_at=?,updated_at=?,deleted_at=?,deleted_by=?,purged_at=? WHERE id=?'
    );

    $stats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'server_newer' => 0];
    $topicStats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'target_newer' => 0];
    $termStats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'target_newer' => 0];
    $rawStats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'target_newer' => 0];
    $pdo->beginTransaction();
    try {
        foreach ($payload['topics'] as $row) {
            [$id, $departmentCode, $chapter, $title, $kind, $frequency, $sort, $updatedAt, $deletedAt]
                = validate_topic_row($row);
            $departmentStmt->execute([$departmentCode]);
            $departmentId = $departmentStmt->fetchColumn();
            if ($departmentId === false) throw new RuntimeException('จับคู่ฝ่ายของหัวข้อไม่ได้: ' . $title);
            $syncTopicFindStmt->execute([$id]);
            $current = $syncTopicFindStmt->fetch();
            $values = [(int)$departmentId, $chapter, $title, $kind, $frequency,
                $row['columns_json'] ?? null, $row['chart_json'] ?? null, $sort, $updatedAt, $deletedAt];
            if (!$current) {
                $syncTopicInsertStmt->execute(array_merge([$id], $values));
                $topicStats['inserted']++;
            } elseif (topic_signature($current) === topic_signature($row)) {
                $topicStats['unchanged']++;
            } elseif ((string)$current['updated_at'] > $updatedAt) {
                $topicStats['target_newer']++;
            } else {
                $syncTopicUpdateStmt->execute(array_merge($values, [$id]));
                $topicStats['updated']++;
            }
        }

        foreach ($payload['terms'] as $row) {
            [$year, $term, $currentFlag, $published, $publishedAt, $updatedAt, $deletedAt] = validate_term_row($row);
            $syncTermFindStmt->execute([$year, $term]);
            $current = $syncTermFindStmt->fetch();
            if (!$current) {
                $syncTermInsertStmt->execute([$year, $term, $currentFlag, $published, $publishedAt, $updatedAt, $deletedAt]);
                $termStats['inserted']++;
            } elseif (term_signature($current) === term_signature($row)) {
                $termStats['unchanged']++;
            } elseif ((string)$current['updated_at'] > $updatedAt) {
                $termStats['target_newer']++;
            } else {
                $syncTermUpdateStmt->execute([$currentFlag, $published, $publishedAt, $updatedAt, $deletedAt, $year, $term]);
                $termStats['updated']++;
            }
        }
        $currentTerms = $pdo->query(
            'SELECT id FROM terms WHERE is_current=1 AND deleted_at IS NULL ORDER BY updated_at DESC, academic_year DESC, id DESC'
        )->fetchAll(PDO::FETCH_COLUMN);
        if (count($currentTerms) > 1) {
            $marks = implode(',', array_fill(0, count($currentTerms) - 1, '?'));
            $clear = array_slice(array_map('intval', $currentTerms), 1);
            $pdo->prepare('UPDATE terms SET is_current=0 WHERE id IN (' . $marks . ')')->execute($clear);
        }

        foreach ($payload['records'] as $row) {
            [$localTopicId, $departmentCode, $topicTitle, $year, $term, $dataJson, $updatedAt, $deletedAt] = validate_record_row($row);
            // ID ของหัวข้อคงเดิมระหว่าง Local/Server เป็นตัวเลือกแรก เพื่อผ่านกรณีชื่อซ้ำจาก migration เก่า
            $topicIdStmt->execute([$localTopicId]);
            $topicId = $topicIdStmt->fetchColumn();
            if ($topicId === false) {
                $topicStmt->execute([$departmentCode, $topicTitle]);
                $topicIds = $topicStmt->fetchAll(PDO::FETCH_COLUMN);
                if (count($topicIds) !== 1) {
                    throw new RuntimeException('จับคู่หัวข้อบนเซิร์ฟเวอร์ไม่ได้หรือหัวข้อซ้ำ: ' . $topicTitle);
                }
                $topicId = $topicIds[0];
            }
            if ($deletedAt === null) verify_record_images($dataJson);

            $updatedBy = null;
            $username = trim((string) ($row['updated_by_username'] ?? ''));
            if ($username !== '') {
                $userStmt->execute([$username]);
                $userId = $userStmt->fetchColumn();
                $updatedBy = $userId === false ? null : (int) $userId;
            }

            $topicId = (int) $topicId;
            $termStmt->execute([$year]);
            $findStmt->execute([$topicId, $year, $term]);
            $current = $findStmt->fetch();
            if (!$current) {
                $insertStmt->execute([$topicId, $year, $term, $dataJson, $updatedBy, $updatedAt, $deletedAt]);
                $stats['inserted']++;
                continue;
            }
            if (record_signature($current) === record_signature($row)) {
                $stats['unchanged']++;
                continue;
            }
            // ข้อมูลจาก migration เดิมมี updated_by=NULL และอาจถูก NOW() ทุกครั้งที่ Deploy
            // จึงยอมให้ Local แทนที่ได้ แต่ข้อมูลที่ผู้ใช้แก้บนเซิร์ฟเวอร์จริงจะไม่ถูกทับถ้าใหม่กว่า
            if ((string) $current['updated_at'] > $updatedAt) {
                $stats['server_newer']++;
                continue;
            }
            $updateStmt->execute([$dataJson, $updatedBy, $updatedAt, $deletedAt, (int) $current['id']]);
            $stats['updated']++;
        }

        foreach ($payload['raw_documents'] as $row) {
            [$departmentCode, $year, $originalName, $storedName, $mimeType, $fileSize, $uploadedByName, $updatedAt]
                = validate_raw_document_row($row, true);
            $departmentStmt->execute([$departmentCode]);
            $departmentId = $departmentStmt->fetchColumn();
            $userStmt->execute([$uploadedByName]);
            $uploadedBy = $userStmt->fetchColumn();
            if ($departmentId === false) {
                throw new RuntimeException('จับคู่ฝ่ายของข้อมูลดิบไม่ได้: ' . $originalName);
            }
            // ชื่อบัญชี Local/Server อาจไม่เหมือนกัน แม้เป็นฝ่ายเดียวกัน
            // ถ้าหาชื่อเดิมไม่พบ ให้ผูกกับบัญชีของฝ่ายปลายทาง หรือผู้ดูแลระบบปลายทาง
            if ($uploadedBy === false) {
                $departmentUserStmt->execute([(int) $departmentId]);
                $uploadedBy = $departmentUserStmt->fetchColumn();
            }
            if ($uploadedBy === false) {
                $adminUserStmt->execute();
                $uploadedBy = $adminUserStmt->fetchColumn();
            }
            if ($uploadedBy === false) {
                throw new RuntimeException('ไม่พบบัญชีที่ใช้ผูกข้อมูลดิบในฐานปลายทาง: ' . $originalName);
            }
            $deletedBy = null;
            $deletedByName = trim((string) ($row['deleted_by_username'] ?? ''));
            if ($deletedByName !== '') {
                $userStmt->execute([$deletedByName]);
                $deletedUserId = $userStmt->fetchColumn();
                $deletedBy = $deletedUserId === false ? null : (int) $deletedUserId;
            }
            $values = [(int) $departmentId, $year, $originalName, $mimeType, $fileSize,
                (string) ($row['description'] ?? ''), $row['sender_name'] ?? null, (int) $uploadedBy,
                (string) $row['uploaded_at'], $updatedAt, $row['deleted_at'] ?? null, $deletedBy, $row['purged_at'] ?? null];
            $termStmt->execute([$year]);
            $rawFindStmt->execute([$storedName]);
            $current = $rawFindStmt->fetch();
            if (!$current) {
                $rawInsertStmt->execute(array_merge(array_slice($values, 0, 3), [$storedName], array_slice($values, 3)));
                $rawStats['inserted']++;
            } elseif (raw_document_signature($current) === raw_document_signature($row)) {
                $rawStats['unchanged']++;
            } elseif ((string) $current['updated_at'] > $updatedAt) {
                $rawStats['target_newer']++;
            } else {
                $rawUpdateStmt->execute(array_merge($values, [(int) $current['id']]));
                $rawStats['updated']++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    echo 'TOPIC_SYNC_IMPORT inserted=' . $topicStats['inserted']
        . ' updated=' . $topicStats['updated']
        . ' unchanged=' . $topicStats['unchanged']
        . ' target_newer=' . $topicStats['target_newer'] . PHP_EOL;
    echo 'TERM_SYNC_IMPORT inserted=' . $termStats['inserted']
        . ' updated=' . $termStats['updated']
        . ' unchanged=' . $termStats['unchanged']
        . ' target_newer=' . $termStats['target_newer'] . PHP_EOL;
    echo 'LOCAL_SYNC_IMPORT inserted=' . $stats['inserted']
        . ' updated=' . $stats['updated']
        . ' unchanged=' . $stats['unchanged']
        . ' server_newer=' . $stats['server_newer'] . PHP_EOL;
    echo 'RAW_SYNC_IMPORT inserted=' . $rawStats['inserted']
        . ' updated=' . $rawStats['updated']
        . ' unchanged=' . $rawStats['unchanged']
        . ' target_newer=' . $rawStats['target_newer'] . PHP_EOL;
}

try {
    $action = $argv[1] ?? '';
    $path = $argv[2] ?? '';
    if (!in_array($action, ['export', 'compare', 'import'], true) || $path === '') {
        sync_fail('Usage: php deploy-data-sync.php export|compare|import <json-file>');
    }
    if ($action === 'export') {
        export_local_records($path);
    } elseif ($action === 'compare') {
        compare_incoming_records($path);
    } else {
        import_local_records($path);
    }
} catch (Throwable $e) {
    sync_fail('LOCAL_SYNC_ERROR: ' . $e->getMessage());
}

