<?php
// ตรวจว่าทั้ง Local และ Server เปลี่ยนรายการเดียวกันจาก baseline ล่าสุดหรือไม่
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function load_snapshot($path)
{
    $data=json_decode((string)@file_get_contents($path),true);
    if(!is_array($data)||($data['format']??'')!=='school-info-local-record-sync')throw new RuntimeException('ไฟล์ snapshot ไม่ถูกต้อง: '.$path);
    return $data;
}
function record_map($snapshot)
{
    $out=[];
    foreach($snapshot['records']??[] as $r){
        $key=(string)($r['department_code']??'').'|'.(int)($r['topic_id']??0).'|'.(int)($r['academic_year']??0);
        $out[$key]=['hash'=>hash('sha256',(string)($r['data_json']??'').'|'.(string)($r['deleted_at']??'')),'label'=>(int)$r['academic_year'].' · '.(string)$r['topic_title']];
    }
    return $out;
}
function raw_map($snapshot)
{
    $out=[];
    foreach($snapshot['raw_documents']??[] as $r){
        $key=(string)($r['stored_name']??'');$copy=$r;unset($copy['updated_at']);
        $out[$key]=['hash'=>hash('sha256',json_encode($copy,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)),'label'=>(int)$r['academic_year'].' · '.(string)$r['original_name']];
    }
    return $out;
}
function state_group($local,$server)
{
    $keys=array_unique(array_merge(array_keys($local),array_keys($server)));$out=[];
    foreach($keys as $key){$out[$key]=['local'=>$local[$key]['hash']??'__MISSING__','server'=>$server[$key]['hash']??'__MISSING__','label'=>$local[$key]['label']??$server[$key]['label']??$key];}
    ksort($out);return $out;
}
function conflict_group($name,$local,$server,$base)
{
    $keys=array_unique(array_merge(array_keys($local),array_keys($server),array_keys($base)));$out=[];
    foreach($keys as $key){
        $lh=$local[$key]['hash']??'__MISSING__';$sh=$server[$key]['hash']??'__MISSING__';$b=$base[$key]??null;
        if($b===null){if($lh!==$sh&&$lh!=='__MISSING__'&&$sh!=='__MISSING__')$out[]=[$name,$local[$key]['label']??$server[$key]['label']??$key];continue;}
        if($lh!==($b['local']??'__MISSING__')&&$sh!==($b['server']??'__MISSING__')&&$lh!==$sh)$out[]=[$name,$local[$key]['label']??$server[$key]['label']??$b['label']??$key];
    }
    return $out;
}

try{
    $action=$argv[1]??'';$localPath=$argv[2]??'';$serverPath=$argv[3]??'';$statePath=$argv[4]??'';
    if(!in_array($action,['check','save'],true)||$statePath==='')throw new RuntimeException('Usage: php sync-conflict-check.php check|save local.json server.json state.json');
    $local=load_snapshot($localPath);$server=load_snapshot($serverPath);
    $lr=record_map($local);$sr=record_map($server);$ld=raw_map($local);$sd=raw_map($server);
    if($action==='save'){
        $state=['format'=>'school-info-sync-baseline','version'=>1,'saved_at'=>date(DATE_ATOM),'records'=>state_group($lr,$sr),'raw_documents'=>state_group($ld,$sd)];
        $json=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        if($json===false||file_put_contents($statePath,$json,LOCK_EX)===false)throw new RuntimeException('บันทึก baseline ไม่สำเร็จ');
        echo 'SYNC_BASELINE_SAVED records='.count($state['records']).' raw_documents='.count($state['raw_documents']).PHP_EOL;exit(0);
    }
    if(!is_file($statePath)){fwrite(STDERR,"SYNC_BASELINE_MISSING\n");exit(3);}
    $base=json_decode((string)file_get_contents($statePath),true);
    if(!is_array($base)||($base['format']??'')!=='school-info-sync-baseline')throw new RuntimeException('ไฟล์ baseline ไม่ถูกต้อง');
    $conflicts=array_merge(conflict_group('ข้อมูลหัวข้อ',$lr,$sr,$base['records']??[]),conflict_group('ข้อมูลดิบ',$ld,$sd,$base['raw_documents']??[]));
    echo 'SYNC_DIVERGENCES='.count($conflicts).PHP_EOL;
    foreach(array_slice($conflicts,0,50) as $c)echo '[ทั้งสองฝั่งเปลี่ยน ใช้เวลาล่าสุด '.$c[0].'] '.$c[1].PHP_EOL;
    if(count($conflicts)>50)echo '...แสดงสูงสุด 50 รายการ'.PHP_EOL;
    exit(0);
}catch(Throwable $e){fwrite(STDERR,'SYNC_CONFLICT_ERROR: '.$e->getMessage().PHP_EOL);exit(2);}
