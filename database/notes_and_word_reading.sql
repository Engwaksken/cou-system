-- STICKY NOTES + DAILY WORD READING BY ZONE
-- Back up the database first, then run this file once. It is safe to re-run.
--
-- 1. My Notes: members can choose a colour for each note and pin notes to the top.
--    Until this is run, colours are given automatically and there is no pin button.
-- 2. word_reading.view: see how many members read the Word each day, per zone and by name.
--    Administrators always have it. It is given here to clergy roles that already exist; give it to others,
--    such as zone leaders, under Users > Permissions.

SET @has_table = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_notebook');
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_notebook' AND COLUMN_NAME = 'color');
SET @sql = IF(@has_table = 1 AND @has_col = 0, 'ALTER TABLE member_notebook ADD COLUMN color VARCHAR(10) NULL AFTER note_date, ADD COLUMN is_pinned TINYINT(1) NOT NULL DEFAULT 0 AFTER color', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Roles are given the permission only the first time, so later changes on the Permissions page are kept.
SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'word_reading.view');

INSERT INTO permissions(permission_key,permission_name,module_name) VALUES
('word_reading.view','See daily Word reading by zone and member','Member Content')
ON DUPLICATE KEY UPDATE permission_name=VALUES(permission_name),module_name=VALUES(module_name);

INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users
      WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop')) r
JOIN permissions p ON p.permission_key = 'word_reading.view'
WHERE @is_new = 1;
