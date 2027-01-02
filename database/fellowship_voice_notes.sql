-- VOICE NOTES FOR TESTIMONIES AND PRAYER REQUESTS
-- Run database/faith_growth.sql first. Back up the database, then run this file once. It is safe to re-run.
-- It adds two columns to each table; it changes and removes nothing. Until it is run, the app offers writing only.

SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_testimonies') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_testimonies' AND COLUMN_NAME = 'voice_file') = 0,
    'ALTER TABLE member_testimonies ADD COLUMN voice_file VARCHAR(60) NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_testimonies') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_testimonies' AND COLUMN_NAME = 'voice_seconds') = 0,
    'ALTER TABLE member_testimonies ADD COLUMN voice_seconds SMALLINT UNSIGNED NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_prayer_requests') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_prayer_requests' AND COLUMN_NAME = 'voice_file') = 0,
    'ALTER TABLE member_prayer_requests ADD COLUMN voice_file VARCHAR(60) NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_prayer_requests') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_prayer_requests' AND COLUMN_NAME = 'voice_seconds') = 0,
    'ALTER TABLE member_prayer_requests ADD COLUMN voice_seconds SMALLINT UNSIGNED NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
