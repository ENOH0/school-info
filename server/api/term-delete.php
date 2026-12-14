<?php
// ลบได้เฉพาะเล่มว่างที่ยังไม่เผยแพร่และไม่ใช่ปีปัจจุบัน
require __DIR__ . '/lib.php';
require_method('POST');
require_admin();
$in = read_json();
$id = (int) ($in['id'] ?? 0);
$confirmYear = (int) ($in['confirmYear'] ?? 0);
$pdo = db();
$pdo->beginTransaction();
try {
    $q = $pdo->prepare('SELECT academic_year,is_current,is_published FROM terms WHERE id=? AND deleted_at IS NULL FOR UPDATE');
    $q->execute([$id]);
    $term = $q->fetch();
    if (!$term)
        fail('ไม่พบเล่มปีการศึกษานี้', 404);
    $year = (int) $term['academic_year'];
    if ($confirmYear !== $year)
        fail('กรุณาพิมพ์ปีการศึกษาให้ตรงเพื่อยืนยัน');
    if ((int) $term['is_current'] === 1)
        fail('ลบปีการศึกษาปัจจุบันไม่ได้ กรุณาตั้งปีอื่นเป็นปัจจุบันก่อน', 409);
    if ((int) $term['is_published'] === 1)
        fail('ลบเล่มที่เผยแพร่แล้วไม่ได้ กรุณายกเลิกเผยแพร่ก่อน', 409);
    $r = $pdo->prepare('SELECT COUNT(*) FROM records WHERE academic_year=? AND deleted_at IS NULL');
    $r->execute([$year]);
    $records = (int) $r->fetchColumn();
    $d = $pdo->prepare('SELECT COUNT(*) FROM raw_documents WHERE academic_year=? AND deleted_at IS NULL AND purged_at IS NULL');
    $d->execute([$year]);
    $documents = (int) $d->fetchColumn();
    if ($records > 0 || $documents > 0)
        fail("เล่มปี $year ยังมีข้อมูล $records หัวข้อ และข้อมูลดิบ $documents ไฟล์ จึงลบไม่ได้", 409);
    $pdo->prepare('UPDATE terms SET deleted_at=NOW(),updated_at=NOW() WHERE id=?')->execute([$id]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction())
        $pdo->rollBack();
    throw $e;
}
json_out(['ok' => true]);
