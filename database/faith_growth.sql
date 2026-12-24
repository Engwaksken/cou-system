-- SPIRITUAL GROWTH FOR MEMBERS
-- Back up the database first, then run this file once. It is safe to re-run. It adds; it changes and removes nothing.
--
-- 1. Service summaries: sermon title, memory verse, reflection questions and prayer points.
-- 2. Daily devotionals, weekly Scripture readings, Bible study lessons and discipleship programmes (Faith Lessons).
-- 3. Members' testimonies and prayer requests, which leaders review.
-- 4. Permissions, given to clergy (and to the secretary where that role already manages the page).
--    Change them any time under Users > Permissions.

SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'church_services') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'church_services' AND COLUMN_NAME = 'sermon_title') = 0,
    'ALTER TABLE church_services ADD COLUMN sermon_title VARCHAR(255) NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'church_services') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'church_services' AND COLUMN_NAME = 'memory_verse') = 0,
    'ALTER TABLE church_services ADD COLUMN memory_verse TEXT NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'church_services') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'church_services' AND COLUMN_NAME = 'reflection_questions') = 0,
    'ALTER TABLE church_services ADD COLUMN reflection_questions TEXT NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'church_services') = 1
    AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'church_services' AND COLUMN_NAME = 'prayer_points') = 0,
    'ALTER TABLE church_services ADD COLUMN prayer_points TEXT NULL', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS faith_content (
    id INT AUTO_INCREMENT PRIMARY KEY,
    content_type VARCHAR(20) NOT NULL,            -- devotional, reading, study or discipleship
    title VARCHAR(200) NOT NULL,
    series VARCHAR(180) NULL,                     -- the study or programme a lesson belongs to
    lesson_no SMALLINT UNSIGNED NULL,
    content_date DATE NULL,                       -- the day of a devotional, the first day of a reading week
    scripture_reference VARCHAR(255) NULL,
    body MEDIUMTEXT NOT NULL,
    questions TEXT NULL,
    prayer_point TEXT NULL,
    status ENUM('Draft','Published') NOT NULL DEFAULT 'Draft',
    published_at DATETIME NULL,
    created_by INT NULL,
    updated_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_faith_type (content_type, status, content_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS member_testimonies (
    id INT AUTO_INCREMENT PRIMARY KEY,
    member_id INT NOT NULL,
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    show_name TINYINT(1) NOT NULL DEFAULT 1,
    status ENUM('Pending','Approved','Declined','Withdrawn') NOT NULL DEFAULT 'Pending',
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_testimony_status (status, reviewed_at),
    KEY idx_testimony_member (member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS member_prayer_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    member_id INT NOT NULL,
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    share_with ENUM('Leaders','Church') NOT NULL DEFAULT 'Leaders',
    show_name TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('Pending','Praying','Answered','Withdrawn') NOT NULL DEFAULT 'Pending',
    on_wall TINYINT(1) NOT NULL DEFAULT 0,        -- a leader has put it on the church's prayer list
    reply TEXT NULL,                              -- from a leader, seen only by the member
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_request_status (status, created_at),
    KEY idx_request_member (member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Roles are given a permission only the first time, so later changes on the Permissions page are kept.

SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'faith_content.manage');
INSERT INTO permissions(permission_key,permission_name,module_name) VALUES ('faith_content.manage','Publish devotionals, readings, Bible studies and discipleship lessons','Member Content')
ON DUPLICATE KEY UPDATE module_name=module_name;
INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop','secretary')) r
JOIN permissions p ON p.permission_key = 'faith_content.manage'
WHERE @is_new = 1;

SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'testimonies.manage');
INSERT INTO permissions(permission_key,permission_name,module_name) VALUES ('testimonies.manage','Review testimonies from members','Member Content')
ON DUPLICATE KEY UPDATE module_name=module_name;
INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop')) r
JOIN permissions p ON p.permission_key = 'testimonies.manage'
WHERE @is_new = 1;

SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'prayer_requests.manage');
INSERT INTO permissions(permission_key,permission_name,module_name) VALUES ('prayer_requests.manage','Read and answer prayer requests from members','Member Content')
ON DUPLICATE KEY UPDATE module_name=module_name;
INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop')) r
JOIN permissions p ON p.permission_key = 'prayer_requests.manage'
WHERE @is_new = 1;

SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'church_services.manage');
INSERT INTO permissions(permission_key,permission_name,module_name) VALUES ('church_services.manage','Publish church services and their summaries','Member Content')
ON DUPLICATE KEY UPDATE module_name=module_name;
INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop','secretary')) r
JOIN permissions p ON p.permission_key = 'church_services.manage'
WHERE @is_new = 1;

SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'announcements.manage');
INSERT INTO permissions(permission_key,permission_name,module_name) VALUES ('announcements.manage','Publish announcements','Member Content')
ON DUPLICATE KEY UPDATE module_name=module_name;
INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop','secretary')) r
JOIN permissions p ON p.permission_key = 'announcements.manage'
WHERE @is_new = 1;

SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'church_programs.manage');
INSERT INTO permissions(permission_key,permission_name,module_name) VALUES ('church_programs.manage','Publish church programs','Member Content')
ON DUPLICATE KEY UPDATE module_name=module_name;
INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop','secretary')) r
JOIN permissions p ON p.permission_key = 'church_programs.manage'
WHERE @is_new = 1;

SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'church_theme.manage');
INSERT INTO permissions(permission_key,permission_name,module_name) VALUES ('church_theme.manage','Manage the annual church theme','Member Content')
ON DUPLICATE KEY UPDATE module_name=module_name;
INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop','secretary')) r
JOIN permissions p ON p.permission_key = 'church_theme.manage'
WHERE @is_new = 1;

SET @is_new = (SELECT COUNT(*) = 0 FROM permissions WHERE permission_key = 'harvests.manage');
INSERT INTO permissions(permission_key,permission_name,module_name) VALUES ('harvests.manage','Manage annual harvests','Member Content')
ON DUPLICATE KEY UPDATE module_name=module_name;
INSERT IGNORE INTO role_permissions(role,permission_id,allowed)
SELECT r.role, p.id, 1
FROM (SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users WHERE LOWER(TRIM(role)) IN ('vicar','pastor','priest','priest_in_charge','vicar_priest_in_charge','reverend','archdeacon','bishop','secretary')) r
JOIN permissions p ON p.permission_key = 'harvests.manage'
WHERE @is_new = 1;
