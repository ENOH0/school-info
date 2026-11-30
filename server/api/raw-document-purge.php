<?php
// ลบเอกสารที่อยู่ในถังขยะออกจากฐานข้อมูลและดิสก์อย่างถาวร
require __DIR__.'/lib.php';require __DIR__.'/raw-document-lib.php';require_method('POST');
$me=require_login();$in=read_json();$r=find_raw_document($in['id']??0);require_raw_document_edit($me,$r);
if(($in['confirm']??'')!=='DELETE')fail('กรุณายืนยันการลบถาวร');
if($r['deleted_at']===null)fail('ต้องย้ายเอกสารเข้าถังขยะก่อนลบถาวร',409);
$path=raw_documents_dir().'/'.$r['stored_name'];$temp=$path.'.delete-'.bin2hex(random_bytes(4));$moved=false;
if(is_file($path)){if(!@rename($path,$temp))fail('เตรียมลบไฟล์ไม่สำเร็จ กรุณาตรวจสิทธิ์โฟลเดอร์',500);$moved=true;}
db()->beginTransaction();
try{
  audit_log($me,'delete','raw_document',$r['id'],$r['department_id'],null,$r['academic_year'],'ลบถาวร: '.$r['original_name'],
    ['description'=>$r['description'],'senderName'=>$r['sender_name'],'deletedAt'=>$r['deleted_at'],'fileSize'=>(int)$r['file_size']],null);
  db()->prepare('UPDATE raw_documents SET purged_at=NOW(),updated_at=NOW() WHERE id=? AND deleted_at IS NOT NULL')->execute([(int)$r['id']]);
  db()->commit();
}catch(Throwable $e){if(db()->inTransaction())db()->rollBack();if($moved)@rename($temp,$path);throw $e;}
if($moved&&!@unlink($temp))error_log('[school-info] ลบไฟล์ถาวรไม่สำเร็จ: '.$temp);
json_out(['ok'=>true]);
