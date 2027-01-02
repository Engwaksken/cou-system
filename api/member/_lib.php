<?php
declare(strict_types=1);

/**
 * Helpers for the member mobile app API: JSON responses, bearer-token authentication,
 * sign-in throttling and small query helpers. Tables: database/member_mobile_api.sql.
 */

const MAPI_TOKEN_DAYS = 90;
const MAPI_LOCK_MINUTES = 15;
const MAPI_MAX_FAILS_PER_IDENTIFIER = 5;
const MAPI_MAX_FAILS_PER_IP = 20;
const MAPI_RESET_CODE_MINUTES = 15;
const MAPI_RESET_MAX_TRIES = 5;
const MAPI_RESET_MAX_REQUESTS = 3;       // per number per hour
const MAPI_RESET_MAX_REQUESTS_PER_IP = 10; // per hour

function mapi_json(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function mapi_ok(array $data = []): never
{
    mapi_json(200, ['success' => true] + $data);
}

function mapi_fail(int $status, string $message): never
{
    mapi_json($status, ['success' => false, 'message' => $message]);
}

/** Request body as an array: JSON or form-encoded. */
function mapi_input(): array
{
    static $input = null;
    if ($input !== null) return $input;
    $raw = file_get_contents('php://input') ?: '';
    $json = json_decode($raw, true);
    return $input = is_array($json) ? $json : $_POST;
}

function mapi_str(array $input, string $key, int $max = 255): string
{
    $value = trim((string)($input[$key] ?? ''));
    return mb_substr($value, 0, $max);
}

function mapi_require_method(string $method): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) mapi_fail(405, 'Method not allowed.');
}

function mapi_table(mysqli $conn, string $table): bool
{
    static $cache = [];
    if (!array_key_exists($table, $cache)) {
        $stmt = $conn->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $stmt->bind_param('s', $table);
        $stmt->execute();
        $cache[$table] = (int)$stmt->get_result()->fetch_row()[0] > 0;
        $stmt->close();
    }
    return $cache[$table];
}

function mapi_column(mysqli $conn, string $table, string $column): bool
{
    static $cache = [];
    $key = "$table.$column";
    if (!array_key_exists($key, $cache)) {
        $stmt = $conn->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $stmt->bind_param('ss', $table, $column);
        $stmt->execute();
        $cache[$key] = (int)$stmt->get_result()->fetch_row()[0] > 0;
        $stmt->close();
    }
    return $cache[$key];
}

/** Rows from a prepared query; $params are bound with $types. */
function mapi_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function mapi_row(mysqli $conn, string $sql, string $types = '', array $params = []): ?array
{
    return mapi_rows($conn, $sql, $types, $params)[0] ?? null;
}

function mapi_setting(mysqli $conn, string $key, string $default = ''): string
{
    $table = mapi_table($conn, 'site_settings') ? 'site_settings' : (mapi_table($conn, 'settings') ? 'settings' : '');
    if ($table === '') return $default;
    $row = mapi_row($conn, "SELECT setting_value FROM `$table` WHERE setting_key=? LIMIT 1", 's', [$key]);
    return trim((string)($row['setting_value'] ?? '')) ?: $default;
}

function mapi_client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/* ------------------------------------------------------------------ sign-in throttling */

function mapi_is_locked(mysqli $conn, string $identifier): bool
{
    $since = date('Y-m-d H:i:s', time() - MAPI_LOCK_MINUTES * 60);
    $byIdentifier = mapi_row($conn, 'SELECT COUNT(*) c FROM member_api_login_attempts WHERE identifier=? AND attempted_at>=?', 'ss', [$identifier, $since]);
    $byIp = mapi_row($conn, 'SELECT COUNT(*) c FROM member_api_login_attempts WHERE ip_address=? AND attempted_at>=?', 'ss', [mapi_client_ip(), $since]);
    return (int)$byIdentifier['c'] >= MAPI_MAX_FAILS_PER_IDENTIFIER || (int)$byIp['c'] >= MAPI_MAX_FAILS_PER_IP;
}

function mapi_record_failure(mysqli $conn, string $identifier): void
{
    $ip = mapi_client_ip();
    $now = date('Y-m-d H:i:s');
    $stmt = $conn->prepare('INSERT INTO member_api_login_attempts (identifier, ip_address, attempted_at) VALUES (?,?,?)');
    $stmt->bind_param('sss', $identifier, $ip, $now);
    $stmt->execute();
    $stmt->close();
    // Keep the table small: attempts older than a day no longer matter.
    $conn->query("DELETE FROM member_api_login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY");
}

function mapi_clear_failures(mysqli $conn, string $identifier): void
{
    $stmt = $conn->prepare('DELETE FROM member_api_login_attempts WHERE identifier=?');
    $stmt->bind_param('s', $identifier);
    $stmt->execute();
    $stmt->close();
}

/* ------------------------------------------------------------------ members and tokens */

/**
 * Active member account whose member number or pledge number matches $identifier.
 * Returns null when nothing matches, or when the value matches two different members.
 */
function mapi_find_member_account(mysqli $conn, string $identifier): ?array
{
    $pledge = mapi_column($conn, 'members', 'pledge_no') ? 'm.pledge_no=?' : '?=NULL';
    $rows = mapi_rows(
        $conn,
        "SELECT u.id AS user_id, u.password, m.id AS member_id
         FROM members m JOIN users u ON u.id=m.user_id
         WHERE (m.member_no=? OR $pledge)
           AND LOWER(TRIM(COALESCE(u.status,'Active')))='active'
           AND LOWER(TRIM(COALESCE(m.status,'Active')))='active'
         LIMIT 2",
        'ss',
        [$identifier, $identifier]
    );
    return count($rows) === 1 ? $rows[0] : null;
}

/**
 * Active account for a password reset: a member number or pledge number first, otherwise the website username or
 * email of any active user. member_id is 0 when the user has no active member record. Null when nothing matches,
 * or when the value matches more than one account.
 */
function mapi_find_account(mysqli $conn, string $identifier): ?array
{
    $member = mapi_find_member_account($conn, $identifier);
    if ($member) return $member;
    $rows = mapi_rows(
        $conn,
        "SELECT id AS user_id, password FROM users
         WHERE (username=? OR email=?) AND LOWER(TRIM(COALESCE(status,'Active')))='active'
         LIMIT 2",
        'ss',
        [$identifier, $identifier]
    );
    if (count($rows) !== 1) return null;
    return $rows[0] + ['member_id' => mapi_member_id_for_user($conn, (int)$rows[0]['user_id'])];
}

/** The user's active member record, or 0 when there is none. */
function mapi_member_id_for_user(mysqli $conn, int $userId): int
{
    $row = mapi_row($conn, "SELECT id FROM members WHERE user_id=? AND LOWER(TRIM(COALESCE(status,'Active')))='active' ORDER BY id LIMIT 1", 'i', [$userId]);
    return (int)($row['id'] ?? 0);
}

/** Issues a new token and returns it in plain text; only its hash is stored. */
function mapi_issue_token(mysqli $conn, int $userId, int $memberId, string $deviceName): string
{
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $expires = date('Y-m-d H:i:s', time() + MAPI_TOKEN_DAYS * 86400);
    $device = $deviceName !== '' ? $deviceName : null;
    $stmt = $conn->prepare('INSERT INTO member_api_tokens (user_id, member_id, token_hash, device_name, expires_at) VALUES (?,?,?,?,?)');
    $stmt->bind_param('iisss', $userId, $memberId, $hash, $device, $expires);
    $stmt->execute();
    $stmt->close();
    return $token;
}

function mapi_bearer_token(): string
{
    $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($header), $m)) return strtolower($m[1]);
    // Fallback for hosts that strip the Authorization header.
    $alt = trim((string)($_SERVER['HTTP_X_AUTH_TOKEN'] ?? ''));
    return preg_match('/^[a-f0-9]{64}$/i', $alt) ? strtolower($alt) : '';
}

/**
 * The signed-in account for this request, or a 401 response. The login (and the member record, for members)
 * must still be active, so deactivating either ends app access immediately.
 * Users without a member record have member_id 0.
 */
function mapi_auth(mysqli $conn): array
{
    $token = mapi_bearer_token();
    if ($token === '') mapi_fail(401, 'Please sign in.');
    $hash = hash('sha256', $token);
    $session = mapi_row(
        $conn,
        "SELECT t.id AS token_id, t.user_id, t.member_id
         FROM member_api_tokens t
         JOIN users u ON u.id=t.user_id
         LEFT JOIN members m ON m.id=t.member_id AND m.user_id=t.user_id
         WHERE t.token_hash=? AND t.revoked_at IS NULL AND t.expires_at>NOW()
           AND LOWER(TRIM(COALESCE(u.status,'Active')))='active'
           AND (t.member_id=0 OR (m.id IS NOT NULL AND LOWER(TRIM(COALESCE(m.status,'Active')))='active'))
         LIMIT 1",
        's',
        [$hash]
    );
    if (!$session) mapi_fail(401, 'Your session has expired. Please sign in again.');
    // Nothing opens until the member has created their own password.
    if (!in_array((string)($_GET['action'] ?? ''), ['me', 'change_password', 'logout'], true) && login_must_change($conn, (int)$session['user_id'])) {
        mapi_fail(403, 'Please create your own password first: open Profile, then Change password.');
    }
    $id = (int)$session['token_id'];
    $stmt = $conn->prepare('UPDATE member_api_tokens SET last_used_at=NOW() WHERE id=?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    return ['token_id' => $id, 'user_id' => (int)$session['user_id'], 'member_id' => (int)$session['member_id']];
}

/** Member profile returned by the API. */
function mapi_member_profile(mysqli $conn, int $memberId): array
{
    // first_name/last_name are legacy columns that may already be dropped (database/members_full_name.sql).
    $legacy = mapi_column($conn, 'members', 'first_name') && mapi_column($conn, 'members', 'last_name')
        ? "TRIM(CONCAT_WS(' ', m.first_name, m.last_name))"
        : "''";
    $name = mapi_column($conn, 'members', 'full_name')
        ? "COALESCE(NULLIF(TRIM(m.full_name),''), $legacy)"
        : $legacy;
    $optional = [];
    foreach (['pledge_no', 'service_attended', 'gender', 'phone', 'email', 'address', 'joined_date', 'department', 'church_zone_id', 'photo'] as $col) {
        $optional[] = mapi_column($conn, 'members', $col) ? "m.`$col`" : "NULL AS `$col`";
    }
    $row = mapi_row($conn, "SELECT m.id, m.member_no, $name AS full_name, " . implode(', ', $optional) . " FROM members m WHERE m.id=? LIMIT 1", 'i', [$memberId]) ?? [];
    $row['id'] = (int)($row['id'] ?? 0);

    $zoneId = (int)($row['church_zone_id'] ?? 0);
    $row['church_zone_id'] = $zoneId > 0 ? $zoneId : null;
    $row['church_zone'] = null;
    $zones = mapi_zone_source($conn);
    if ($zoneId > 0 && $zones) {
        [$table, $nameCol] = $zones;
        $zone = mapi_row($conn, "SELECT `$nameCol` AS name FROM `$table` WHERE id=? LIMIT 1", 'i', [$zoneId]);
        $row['church_zone'] = $zone['name'] ?? null;
    }

    $photo = trim((string)($row['photo'] ?? ''));
    unset($row['photo']);
    $row['photo_url'] = $photo !== '' && defined('BASE_URL') ? rtrim(BASE_URL, '/') . '/' . ltrim($photo, '/') : null;
    return $row;
}

/**
 * Church zones table and its name column, as [table, column], or null.
 * Older databases use `zones`, newer ones `church_zones` (same lookup as member/profile.php).
 */
function mapi_zone_source(mysqli $conn): ?array
{
    foreach (['church_zones', 'zones'] as $table) {
        if (!mapi_table($conn, $table) || !mapi_column($conn, $table, 'id')) continue;
        foreach (['zone_name', 'name', 'church_zone', 'title', 'zone'] as $col) {
            if (mapi_column($conn, $table, $col)) return [$table, $col];
        }
        return null;
    }
    return null;
}

/** Same password rules as the web member portal (member/profile.php). */
function mapi_password_errors(bool $currentOk, string $new, string $confirm, string $currentHash): array
{
    $errors = [];
    if (!$currentOk) $errors[] = 'Your current password is incorrect.';
    return array_merge($errors, mapi_new_password_errors($new, $confirm, $currentHash));
}

/** Rules for a new password, without checking the current one (also used by reset_password). */
function mapi_new_password_errors(string $new, string $confirm, string $currentHash): array
{
    $errors = [];
    if (strlen($new) < 8) $errors[] = 'The new password must contain at least 8 characters.';
    if (!preg_match('/[A-Z]/', $new)) $errors[] = 'The new password must contain an uppercase letter.';
    if (!preg_match('/[a-z]/', $new)) $errors[] = 'The new password must contain a lowercase letter.';
    if (!preg_match('/\d/', $new)) $errors[] = 'The new password must contain a number.';
    if ($new !== $confirm) $errors[] = 'The new password confirmation does not match.';
    if ($currentHash !== '' && password_verify($new, $currentHash)) $errors[] = 'The new password must be different from your current password.';
    return $errors;
}

/** Name, email and phone on a website login, blank when missing. */
function mapi_user_contact(mysqli $conn, int $userId): array
{
    $cols = [];
    foreach (['full_name', 'email', 'phone'] as $col) $cols[] = mapi_column($conn, 'users', $col) ? "`$col`" : "NULL AS `$col`";
    $user = mapi_row($conn, 'SELECT ' . implode(', ', $cols) . ' FROM users WHERE id=? LIMIT 1', 'i', [$userId]) ?? [];
    return array_map(static fn($v) => trim((string)$v), $user + ['full_name' => '', 'email' => '', 'phone' => '']);
}

/* ------------------------------------------------------------------ password reset */

/** Phone and email to send a reset code to; members' own details first, then the login's. */
function mapi_reset_contacts(mysqli $conn, int $memberId, int $userId): array
{
    $cols = [];
    foreach (['full_name', 'phone', 'email'] as $col) $cols[] = mapi_column($conn, 'members', $col) ? "`$col`" : "NULL AS `$col`";
    $member = mapi_row($conn, 'SELECT ' . implode(', ', $cols) . ' FROM members WHERE id=? LIMIT 1', 'i', [$memberId]) ?? [];
    $email = trim((string)($member['email'] ?? ''));
    $user = mapi_user_contact($conn, $userId);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $email = $user['email'];
    return [
        'name' => trim((string)($member['full_name'] ?? '')) ?: ($user['full_name'] ?: 'Member'),
        'phone' => trim((string)($member['phone'] ?? '')) ?: $user['phone'],
        'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
    ];
}

/** Sends the reset code by SMS and email; true when at least one was sent. */
function mapi_send_reset_code(mysqli $conn, array $contacts, string $code): bool
{
    foreach (['/../../config/mail-function.php', '/../../config/sms-function.php'] as $helper) {
        if (is_file(__DIR__ . $helper)) require_once __DIR__ . $helper;
    }
    $site = mapi_setting($conn, 'site_name', 'Rongoro COU');
    $minutes = MAPI_RESET_CODE_MINUTES;
    $sent = false;

    if ($contacts['phone'] !== '' && function_exists('sendSms')) {
        $sent = sendSms($conn, $contacts['phone'], "Your member app password reset code is $code. It expires in $minutes minutes. Do not share it with anyone.") || $sent;
    }
    if ($contacts['email'] !== '' && function_exists('sendSystemEmail')) {
        $name = htmlspecialchars($contacts['name'], ENT_QUOTES, 'UTF-8');
        $html = "<p>Hello $name,</p><p>A password reset was requested for your " . htmlspecialchars($site, ENT_QUOTES, 'UTF-8') . " member account.</p>"
            . "<p>Your reset code is:</p><p style=\"font-size:28px;font-weight:700;letter-spacing:6px;\">$code</p>"
            . "<p>The code expires in $minutes minutes. Do not share it with anyone.</p>"
            . "<p>If you did not ask to reset your password, you can ignore this email; your password has not changed.</p>";
        $text = "Hello {$contacts['name']},

Your $site password reset code is $code. It expires in $minutes minutes. Do not share it with anyone.

"
            . "If you did not ask to reset your password, you can ignore this email.";
        $sent = sendSystemEmail($conn, $contacts['email'], $contacts['name'], "$site password reset code", $html, $text) || $sent;
    }
    return $sent;
}

/** Stops with 403 when this login has no member record. */
function mapi_require_member(array $auth, string $message = 'This part of the app is for church members.'): void
{
    if ($auth['member_id'] <= 0) mapi_fail(403, $message);
}

/** The signed-in login, for the app: name, role and whether a password must be created first. */
function mapi_account(mysqli $conn, int $userId, int $memberId): array
{
    $user = mapi_row($conn, 'SELECT username, full_name, role FROM users WHERE id=? LIMIT 1', 'i', [$userId]) ?? [];
    return [
        'user_id' => $userId,
        'username' => (string)($user['username'] ?? ''),
        'full_name' => trim((string)($user['full_name'] ?? '')) ?: (string)($user['username'] ?? ''),
        'role' => trim((string)($user['role'] ?? '')),
        'is_member' => $memberId > 0,
        'must_change_password' => login_must_change($conn, $userId),
        // Unions this member belongs to (fathers, mothers), for the My Family & Church menu.
        'unions' => array_values(array_intersect(['fathers', 'mothers'], array_keys(fc_church_sections($conn, $memberId)))),
    ];
}

/**
 * The member's profile; only the name until they have confirmed who they are and created their own password.
 * For a user without a member record, the login's own name and contact details in the same shape.
 */
function mapi_profile(mysqli $conn, int $userId, int $memberId): array
{
    if ($memberId <= 0) {
        $user = mapi_user_contact($conn, $userId);
        $hide = login_must_change($conn, $userId);
        return [
            'id' => 0, 'member_no' => null, 'full_name' => mapi_account($conn, $userId, 0)['full_name'], 'pledge_no' => null,
            'service_attended' => null, 'gender' => null, 'phone' => $hide ? null : ($user['phone'] ?: null),
            'email' => $hide ? null : ($user['email'] ?: null), 'address' => null, 'joined_date' => null, 'department' => null, 'photo_url' => null,
        ];
    }
    $profile = mapi_member_profile($conn, $memberId);
    if (!login_must_change($conn, $userId)) return $profile;
    return ['full_name' => $profile['full_name'], 'id' => $profile['id']] + array_fill_keys(array_keys($profile), null);
}
