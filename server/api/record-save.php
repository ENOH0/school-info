<?php
// บันทึกข้อมูลของหัวข้อ ในปีการศึกษาที่เลือก
// ตาราง:     {"topicId": 3, "academicYear": 2569, "rows": [{"c1": "ม.1", "c2": 150}]}
// ความเรียง: {"topicId": 4, "academicYear": 2569, "text": "..."}
// ทั้งสองแบบแนบรูปได้: "images": [{"file": "abc.jpg", "caption": "คำบรรยาย"}]
// ส่งตารางว่างหรือข้อความว่าง และไม่มีรูป = ลบข้อมูลของปีนั้น
require __DIR__ . '/lib.php';
require_method('POST');
$me = require_login();

$in = read_json();
$topic = find_topic(isset($in['topicId']) ? (int) $in['topicId'] : 0);
if (!can_edit_department($me, $topic['department_id'])) {
    fail('กรอกข้อมูลได้เฉพาะหัวข้อของฝ่ายตัวเอง', 403);
}

$year = isset($in['academicYear']) ? (int) $in['academicYear'] : 0;
$term = 0;

require_period_unlocked($year, $term);

$chk = db()->prepare('SELECT COUNT(*) FROM terms WHERE academic_year = ? AND term = ? AND deleted_at IS NULL');
$chk->execute([$year, $term]);
if (!(int) $chk->fetchColumn()) {
    fail('ไม่พบปีการศึกษานี้ในระบบ');
}

// ===== ตรวจและจัดรูปข้อมูล =====
$text = trim(str_replace(["\r\n", "\r"], "\n", (string) ($in['text'] ?? '')));
if (text_len($text) > 50000) {
    fail('ข้อความยาวเกิน 50,000 ตัวอักษร');
}
$data = $topic['kind'] === 'text' || $text !== '' ? ['text' => $text] : [];
$empty = $text === '';
if ($topic['kind'] === 'table') {
    $columns = topic_columns($topic);
    $rawRows = isset($in['rows']) && is_array($in['rows']) ? $in['rows'] : [];
    if (count($rawRows) > 500) {
        fail('ตารางมีได้ไม่เกิน 500 แถว');
    }
    $rows = [];
    foreach ($rawRows as $n => $raw) {
        if (!is_array($raw)) {
            continue;
        }
        $row = [];
        $hasValue = false;
        foreach ($columns as $c) {
            if ($c['type'] === 'sum') {
                continue; // คอลัมน์ผลรวม คำนวณเองตอนแสดงผล ไม่ต้องเก็บ
            }
            $v = isset($raw[$c['key']]) ? $raw[$c['key']] : null;
            if ($v === '' || $v === null) {
                $row[$c['key']] = null;
                continue;
            }
            if ($c['type'] === 'number') {
                $s = str_replace([',', ' '], '', (string) $v);
                if (!is_numeric($s)) {
                    fail('แถวที่ ' . ($n + 1) . ' คอลัมน์ "' . $c['label'] . '" ต้องเป็นตัวเลข');
                }
                $row[$c['key']] = $s + 0; // แปลงเป็นตัวเลข (จำนวนเต็มหรือทศนิยม)
            } else {
                $s = trim((string) $v);
                if (text_len($s) > 1000) {
                    fail('แถวที่ ' . ($n + 1) . ' คอลัมน์ "' . $c['label'] . '" ยาวเกิน 1,000 ตัวอักษร');
                }
                $row[$c['key']] = $s;
            }
            $hasValue = true;
        }
        if ($hasValue) {
            $rows[] = $row; // ข้ามแถวที่ว่างทั้งแถว
        }
    }
    $data['rows'] = $rows;
    $empty = $empty && count($rows) === 0;
}

$tables = clean_record_tables($in['tables'] ?? []);
if ($tables) {
    $data['tables'] = $tables;
    $empty = false;
}

// ===== รูปแนบ =====
$images = clean_images(isset($in['images']) ? $in['images'] : []);
if (count($images) > 0) {
    $data['images'] = $images;
    $empty = false;
}

// ===== บันทึก: มีแล้วแก้ ไม่มีเพิ่ม ว่างลบ =====
$find = db()->prepare('SELECT id, data_json, deleted_at FROM records WHERE topic_id = ? AND academic_year = ? AND term = ?');
$find->execute([(int) $topic['id'], $year, $term]);
$existing = $find->fetch();
$recordId = $existing ? (int)$existing['id'] : 0;
$beforeData = $existing ? json_decode($existing['data_json'], true) : null;

if ($empty) {
    if ($recordId && $existing['deleted_at'] === null) {
        db()->beginTransaction();
        try {
            db()->prepare('UPDATE records SET deleted_at=NOW(), updated_at=NOW(), updated_by=? WHERE id = ?')
                ->execute([(int)$me['id'], (int)$recordId]);
            audit_log($me, 'delete', 'record', $recordId, $topic['department_id'], $topic['id'], $year, $topic['title'], audit_record_value($topic, $beforeData), null);
            db()->commit();
        } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
    }
    json_out(['ok' => true, 'deleted' => true]);
}

$json = json_encode($data, JSON_UNESCAPED_UNICODE);
if ($json === false || strlen($json) > 1048576) {
    fail('ข้อมูลหัวข้อใหญ่เกิน 1 MB หรือมีข้อความที่บันทึกไม่ได้');
}
db()->beginTransaction();
try {
if ($recordId) {
    db()->prepare('UPDATE records SET data_json = ?, updated_by = ?, updated_at = ?, deleted_at=NULL WHERE id = ?')
        ->execute([$json, (int) $me['id'], now_str(), (int) $recordId]);
    audit_log($me, 'update', 'record', $recordId, $topic['department_id'], $topic['id'], $year, $topic['title'], audit_record_value($topic, $beforeData), audit_record_value($topic, $data));
} else {
    db()->prepare(
        'INSERT INTO records (topic_id, academic_year, term, data_json, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([(int) $topic['id'], $year, $term, $json, (int) $me['id'], now_str()]);
    $recordId = (int)db()->lastInsertId();
    audit_log($me, 'create', 'record', $recordId, $topic['department_id'], $topic['id'], $year, $topic['title'], null, audit_record_value($topic, $data));
}
db()->commit();
} catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }

json_out(['ok' => true, 'deleted' => false, 'updatedAt' => now_str()]);
