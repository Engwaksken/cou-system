-- MOBILE APP SIGN-IN CODES (api/member/)
-- Members who also hold another website role (anything other than "member": leaders, staff, admins)
-- confirm each app sign-in with a 6-digit code emailed to them. Plain members sign straight in.
-- Run once after database/member_mobile_api.sql; safe to re-run.

CREATE TABLE IF NOT EXISTS member_api_login_codes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    member_id INT NOT NULL DEFAULT 0,
    challenge_hash CHAR(64) NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    device_name VARCHAR(120) NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    last_sent_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    UNIQUE KEY uq_member_api_login_challenge (challenge_hash),
    INDEX idx_member_api_login_codes_user (user_id, used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
