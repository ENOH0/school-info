<?php
// ย้ายหัวข้อเข้าถังขยะ โดยเก็บข้อมูลรายปีไว้สำหรับกู้คืน/ซิงก์
require __DIR__ . '/lib.php';
require_method('POST');
$me = require_login();

$in = read_json();
$topic = find_topic(isset($in['id']) ? (int) $in['id'] : 0);
if (!can_edit_department($me, $topic['department_id'])) {
    fail('ลบได้เฉพาะหัวข้อของฝ่ายตัวเอง', 403);
}

db()->beginTransaction();
try {
    audit_log($me,'delete','topic',$topic['id'],$topic['department_id'],$topic['id'],null,$topic['title'],audit_topic_value($topic),null);
    db()->prepare('UPDATE topics SET deleted_at = NOW(), updated_at = NOW() WHERE id = ?')->execute([(int) $topic['id']]);
    db()->commit();
} catch(Throwable $e){if(db()->inTransaction())db()->rollBack();throw $e;}
json_out(['ok' => true]);
