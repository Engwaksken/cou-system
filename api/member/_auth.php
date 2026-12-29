<?php
declare(strict_types=1);

/**
 * Sign-in codes for the mobile app API. Anyone who is not a plain member (leaders, staff, admins, and logins
 * without a member record) confirms each sign-in with a 6-digit code emailed to them.
 * Table: database/mobile_app_login_codes.sql (member_api_login_codes).
 */

const MAPI_LOGIN_CODE_MINUTES = 10;
const MAPI_LOGIN_CODE_MAX_TRIES = 5;

/** True for a login whose website role is something other than plain member. */
function mapi_has_other_role(string $role): bool
{
    $role = strtolower(trim($role));
    return $role !== '' && $role !== 'member';
}

/** "jo****@example.com" */
function mapi_mask_email(string $email): string
{
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) return $email;
    [$name, $domain] = $parts;
    $masked = strlen($name) <= 2 ? substr($name, 0, 1) . '*' : substr($name, 0, 2) . str_repeat('*', max(2, strlen($name) - 2));
    return $masked . '@' . $domain;
}

/** Name, role and email to send the code to: the login's email first, then the member record's. */
function mapi_login_code_contact(mysqli $conn, int $userId, int $memberId): array
{
    $user = mapi_row($conn, 'SELECT full_name, email, role FROM users WHERE id=? LIMIT 1', 'i', [$userId]) ?? [];
    $email = trim((string)($user['email'] ?? ''));
    $name = trim((string)($user['full_name'] ?? ''));
    if ($memberId > 0 && (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '')) {
        $cols = [];
        foreach (['full_name', 'email'] as $col) $cols[] = mapi_column($conn, 'members', $col) ? "`$col`" : "NULL AS `$col`";
        $member = mapi_row($conn, 'SELECT ' . implode(', ', $cols) . ' FROM members WHERE id=? LIMIT 1', 'i', [$memberId]) ?? [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $email = trim((string)($member['email'] ?? ''));
        if ($name === '') $name = trim((string)($member['full_name'] ?? ''));
    }
    return [
        'name' => $name,
        'role' => (string)($user['role'] ?? ''),
        'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
    ];
}

/** Emails a new code and stores a pending sign-in; returns the challenge for the app and the masked email. */
function mapi_start_login_code(mysqli $conn, int $userId, int $memberId, string $device): array
{
    if (!mapi_table($conn, 'member_api_login_codes')) {
        mapi_fail(503, 'Sign-in codes are not set up yet. Please contact the church office.');
    }
    $contact = mapi_login_code_contact($conn, $userId, $memberId);
    if ($contact['email'] === '') {
        mapi_fail(422, 'Your account needs an email address for the sign-in code. Please ask the church office to add one.');
    }
    $code = (string)random_int(100000, 999999);
    if (!mapi_send_login_code($conn, $contact, $code)) {
        mapi_fail(502, 'The sign-in code could not be emailed. Please try again later or contact the church office.');
    }
    $challenge = bin2hex(random_bytes(32));
    $challengeHash = hash('sha256', $challenge);
    $codeHash = password_hash($code, PASSWORD_DEFAULT);
    $deviceValue = $device !== '' ? $device : null;
    $expires = date('Y-m-d H:i:s', time() + MAPI_LOGIN_CODE_MINUTES * 60);
    // Only the newest code works.
    $stmt = $conn->prepare('UPDATE member_api_login_codes SET used_at=NOW() WHERE user_id=? AND used_at IS NULL');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
    $stmt = $conn->prepare('INSERT INTO member_api_login_codes (user_id, member_id, challenge_hash, code_hash, device_name, created_at, last_sent_at, expires_at) VALUES (?,?,?,?,?,NOW(),NOW(),?)');
    $stmt->bind_param('iissss', $userId, $memberId, $challengeHash, $codeHash, $deviceValue, $expires);
    $stmt->execute();
    $stmt->close();
    $conn->query('DELETE FROM member_api_login_codes WHERE created_at < NOW() - INTERVAL 1 DAY');
    return ['challenge' => $challenge, 'masked_email' => mapi_mask_email($contact['email'])];
}

function mapi_send_login_code(mysqli $conn, array $contact, string $code): bool
{
    if (is_file(__DIR__ . '/../../config/mail-function.php')) require_once __DIR__ . '/../../config/mail-function.php';
    if (!function_exists('sendSystemEmail')) return false;
    $site = mapi_setting($conn, 'site_name', defined('APP_NAME') ? APP_NAME : 'Church');
    $name = $contact['name'] !== '' ? $contact['name'] : 'there';
    $minutes = MAPI_LOGIN_CODE_MINUTES;
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeSite = htmlspecialchars($site, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;color:#222;line-height:1.6;">'
        . "<h2 style=\"margin-bottom:8px;\">App sign-in code</h2><p>Hello $safeName,</p>"
        . "<p>A sign-in to the $safeSite app was requested for your account.</p><p>Your code is:</p>"
        . "<div style=\"font-size:30px;font-weight:700;letter-spacing:8px;padding:16px 20px;background:#f4f4f4;border-radius:8px;text-align:center;\">$code</div>"
        . "<p>This code expires in <strong>$minutes minutes</strong>. Do not share it with anyone.</p>"
        . '<p>If you did not try to sign in, change your password.</p></div>';
    $text = "Hello $name,\n\nYour $site app sign-in code is: $code\nThe code expires in $minutes minutes. Do not share it with anyone.";
    try {
        return (bool)sendSystemEmail($conn, $contact['email'], $name, "$site app sign-in code", $html, $text);
    } catch (Throwable $e) {
        error_log('[Member API] login code email: ' . $e->getMessage());
        return false;
    }
}

/** The pending sign-in for a challenge, or null when it is unknown, used, expired or out of tries. */
function mapi_find_login_code(mysqli $conn, string $challenge): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $challenge) || !mapi_table($conn, 'member_api_login_codes')) return null;
    return mapi_row(
        $conn,
        "SELECT c.id, c.user_id, c.member_id, c.code_hash, c.device_name, c.attempts, c.last_sent_at
         FROM member_api_login_codes c JOIN users u ON u.id=c.user_id
         WHERE c.challenge_hash=? AND c.used_at IS NULL AND c.expires_at>NOW() AND c.attempts<?
           AND LOWER(TRIM(COALESCE(u.status,'Active')))='active'
         LIMIT 1",
        'si',
        [hash('sha256', $challenge), MAPI_LOGIN_CODE_MAX_TRIES]
    );
}
