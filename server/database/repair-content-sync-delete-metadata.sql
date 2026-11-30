-- ซ่อมฐานที่เคยบันทึก add-content-sync-metadata.sql เวอร์ชันเก่าว่าใช้แล้ว
-- ไฟล์นี้จงใจใช้ชื่อใหม่และทำซ้ำได้ เพื่อให้คอลัมน์ที่ Delta Sync ต้องใช้มีครบ
SET NAMES utf8mb4;

SET @has_topic_updated := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'topics' AND column_name = 'updated_at'
);
SET @sql := IF(@has_topic_updated = 0,
  'ALTER TABLE topics ADD COLUMN updated_at DATETIME NULL AFTER created_at',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_topic_deleted := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'topics' AND column_name = 'deleted_at'
);
SET @sql := IF(@has_topic_deleted = 0,
  'ALTER TABLE topics ADD COLUMN deleted_at DATETIME NULL AFTER updated_at',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE topics SET updated_at = '2000-01-01 00:00:00' WHERE updated_at IS NULL;
ALTER TABLE topics
  MODIFY updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

SET @has_topic_active_index := (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'topics' AND index_name = 'idx_topics_active'
);
SET @sql := IF(@has_topic_active_index = 0,
  'ALTER TABLE topics ADD KEY idx_topics_active (department_id, deleted_at, sort_order)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_term_updated := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'terms' AND column_name = 'updated_at'
);
SET @sql := IF(@has_term_updated = 0,
  'ALTER TABLE terms ADD COLUMN updated_at DATETIME NULL AFTER published_at',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE terms SET updated_at = '2000-01-01 00:00:00' WHERE updated_at IS NULL;
ALTER TABLE terms
  MODIFY updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

SET @has_term_deleted := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'terms' AND column_name = 'deleted_at'
);
SET @sql := IF(@has_term_deleted = 0,
  'ALTER TABLE terms ADD COLUMN deleted_at DATETIME NULL AFTER updated_at',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_record_deleted := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'records' AND column_name = 'deleted_at'
);
SET @sql := IF(@has_record_deleted = 0,
  'ALTER TABLE records ADD COLUMN deleted_at DATETIME NULL AFTER updated_at',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_record_active_index := (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'records' AND index_name = 'idx_records_active'
);
SET @sql := IF(@has_record_active_index = 0,
  'ALTER TABLE records ADD KEY idx_records_active (academic_year, term, deleted_at)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_raw_purged := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'raw_documents' AND column_name = 'purged_at'
);
SET @sql := IF(@has_raw_purged = 0,
  'ALTER TABLE raw_documents ADD COLUMN purged_at DATETIME NULL AFTER deleted_by',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
