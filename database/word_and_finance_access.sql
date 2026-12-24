-- DAILY WORD FOR MEMBERS + WHO MAY SEE CHURCH FINANCES
-- Back up the database first, then run this file once. It is safe to re-run.
--
-- 1. Bible verses can carry a short reflection and a prayer, shown to members as the Word for Today.
-- 2. finance.view_all: see all collections, totals and financial reports. Administrators always have it.
--    It is given here to the treasurer and to clergy roles that already exist. Give it to other top leaders
--    under Users > Permissions. Staff without it (e.g. wardens) see only the latest Sunday's collections.

SET @has_verses = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bible_verses');
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bible_verses' AND COLUMN_NAME = 'reflection');
SET @sql = IF(@has_verses = 1 AND @has_col = 0, 'ALTER TABLE bible_verses ADD COLUMN reflection TEXT NULL AFTER translation', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bible_verses' AND COLUMN_NAME = 'prayer_point');
SET @sql = IF(@has_verses = 1 AND @has_col = 0, 'ALTER TABLE bible_verses ADD COLUMN prayer_point TEXT NULL AFTER reflection', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Roles are given the permission only the first time, so later changes on the Permissions page are kept.
SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'finance.view_all');

INSERT INTO permissions(permission_key,permission_name,module_name) VALUES
('finance.view_all','See all collections, totals and financial reports (top leaders only)','Finance')
ON DUPLICATE KEY UPDATE permission_name=VALUES(permission_name),module_name=VALUES(module_name);

INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT 'treasurer' AS role
      UNION SELECT DISTINCT LOWER(TRIM(role)) FROM users
      WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop')) r
JOIN permissions p ON p.permission_key = 'finance.view_all'
WHERE @is_new = 1;
