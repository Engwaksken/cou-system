-- Members whose password is the word "password" must create their own.
--
-- These accounts were added together with one shared password, so anyone who knows a member number could sign in.
-- This switches that password off. Each of these members then signs in with their member number or pledge number
-- and the starting password 12345678, confirms the phone number the church has for them, and creates their own.
--
-- Before running: back up the database and update the website first (git pull); the older website does not know
-- the starting password. It changes no names, giving or other
-- member records, and is safe to run more than once.

SET @shared = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

ALTER TABLE users ADD COLUMN IF NOT EXISTS must_change_password TINYINT(1) NOT NULL DEFAULT 0;

-- 1. Who will be changed. Members with no phone number here need one added on the Members page before they can sign in.
SELECT u.username, u.full_name, m.member_no, IF(TRIM(COALESCE(m.phone, '')) = '', 'ADD A PHONE NUMBER', 'ok') AS phone
FROM users u LEFT JOIN members m ON m.user_id = u.id
WHERE BINARY u.password = BINARY @shared AND LOWER(TRIM(u.role)) = 'member'
ORDER BY phone, u.username;

-- 2. Sign these accounts out of the phone app, where the app tables exist.
SET @sql = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'member_api_tokens') > 0,
  'DELETE t FROM member_api_tokens t JOIN users u ON u.id = t.user_id WHERE BINARY u.password = BINARY @shared AND LOWER(TRIM(u.role)) = ''member''',
  'DO 0');
PREPARE sign_out FROM @sql;
EXECUTE sign_out;
DEALLOCATE PREPARE sign_out;

-- 3. Remove the extra "view" permissions these accounts were created with. Members' access is fixed, so they gave
--    nothing, but an account with extra permissions is treated like staff and may not use the starting password.
DELETE p FROM user_permissions p JOIN users u ON u.id = p.user_id
WHERE BINARY u.password = BINARY @shared AND LOWER(TRIM(u.role)) = 'member';

-- 4. Switch the shared password off. '!' can never match a typed password.
UPDATE users SET password = '!', must_change_password = 1
WHERE BINARY password = BINARY @shared AND LOWER(TRIM(role)) = 'member';

-- 5. Should list nobody. Anyone here is staff: set them a new password on the Users page straight away.
SELECT username, full_name, role FROM users WHERE BINARY password = BINARY @shared;
