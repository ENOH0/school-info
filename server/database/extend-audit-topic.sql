-- ให้ประวัติรองรับการเพิ่ม แก้ไข และลบหัวข้อ
ALTER TABLE audit_logs
  MODIFY entity_type ENUM('record','raw_document','topic') NOT NULL;
