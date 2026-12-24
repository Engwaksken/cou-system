<?php
declare(strict_types=1);

/**
 * Finds the account for a sign-in, for the website (includes/login.php) and the app (api/member).
 *
 * Members sign in with their member number or pledge number; everyone can use their username or email.
 * A member who has not chosen a password yet signs in with LOGIN_DEFAULT_PASSWORD and must then create their
 * own before anything else opens, confirming the phone number the church has for them. It is never stored: it works only while users.must_change_password is 1 (or the
 * account still has the retired "Change@..." password), and only for plain members, never for staff or leaders.
 */

const LOGIN_DEFAULT_PASSWORD = '12345678';
const LOGIN_LOCK_MINUTES = 15;
const LOGIN_MAX_FAILS = 5;
const LOGIN_MAX_FAILS_PER_IP = 20;

function login_rows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new RuntimeException($conn->error);
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function login_has_column(mysqli $conn, string $table, string $column): bool
{
    static $cache = [];
    return $cache["$table.$column"] ??= (bool)login_rows($conn, 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?', 'ss', [$table, $column]);
}

/**
 * Active accounts matching a username, member number, email or pledge number, best match first. More than one can
 * match, for example when a family shares an email. by_number is 1 unless only the email matched.
 */
function login_candidates(mysqli $conn, string $identity): array
{
    $identity = trim($identity);
    if ($identity === '') return [];
    $activeMember = "LOWER(TRIM(COALESCE(m.status,'Active')))='active'";
    $pledge = login_has_column($conn, 'members', 'pledge_no') ? "(m.pledge_no=? AND $activeMember)" : '(?=NULL)';
    $flag = login_has_column($conn, 'users', 'must_change_password') ? 'u.must_change_password' : '0';
    $rows = login_rows($conn, "SELECT u.id, u.username, u.email, u.full_name, u.role, u.password, u.status, $flag AS must_change,
            m.id AS member_id, m.member_no, COALESCE($activeMember,0) AS member_active,
            COALESCE(u.username=?,0) AS by_username, COALESCE(m.member_no=? AND $activeMember,0) AS by_member_no, COALESCE($pledge,0) AS by_pledge_no
        FROM users u LEFT JOIN members m ON m.user_id=u.id
        WHERE LOWER(TRIM(COALESCE(u.status,'Active')))='active'
        HAVING by_username=1 OR by_member_no=1 OR by_pledge_no=1 OR u.email=?
        ORDER BY by_username DESC, by_member_no DESC, by_pledge_no DESC, member_active DESC, m.id", 'ssss', [$identity, $identity, $identity, $identity]);
    $users = [];
    foreach ($rows as $row) {
        $row['by_number'] = (int)($row['by_username'] || $row['by_member_no'] || $row['by_pledge_no']);
        $users[(int)$row['id']] ??= $row;
    }
    return array_values($users);
}

/** The retired automatic passwords: "Change@" and the digits of the member number. */
function login_legacy_passwords(string $memberNo): array
{
    $base = 'Change@' . preg_replace('/\D+/', '', $memberNo);
    return [$base, $base . '@1234', $base . '1234'];
}

/** True when this is a plain member who has not chosen a password yet. */
function login_default_allowed(mysqli $conn, array $user): bool
{
    if ((int)($user['member_id'] ?? 0) <= 0 || !(int)($user['member_active'] ?? 0)) return false;
    if (!in_array(strtolower(trim((string)$user['role'])), ['', 'member'], true)) return false;
    // A member given extra permissions is treated like staff.
    if (login_has_column($conn, 'user_permissions', 'allowed')
        && login_rows($conn, 'SELECT 1 FROM user_permissions WHERE user_id=? AND allowed=1 LIMIT 1', 'i', [(int)$user['id']])) return false;
    if ((int)$user['must_change'] === 1) return true;
    foreach (login_legacy_passwords((string)$user['member_no']) as $old) {
        if (password_verify($old, (string)$user['password'])) return true;
    }
    return false;
}

/**
 * The account for these sign-in details. Returns ['user' => ?array, 'default' => bool, 'message' => ?string];
 * 'default' is true when the starting password was used.
 */
function login_match(mysqli $conn, string $identity, string $password): array
{
    $users = login_candidates($conn, $identity);
    // Same work when nothing matches, so the response time does not reveal which numbers exist.
    if (!$users) password_verify($password, '$2y$10$abcdefghijklmnopqrstuuS0v1n6cZz7vZ0m0iJb0o8Kf1mO3p5Hq');
    foreach ($users as $user) {
        if (password_verify($password, (string)$user['password'])) return ['user' => $user, 'default' => $password === LOGIN_DEFAULT_PASSWORD, 'message' => null];
    }
    if ($password === LOGIN_DEFAULT_PASSWORD) {
        $new = array_values(array_filter($users, static fn($u) => $u['by_number'] && login_default_allowed($conn, $u)));
        if (count($new) === 1) return ['user' => $new[0], 'default' => true, 'message' => null];
        // One member's number is another member's pledge number: never guess whose account it is.
        if ($new) return ['user' => null, 'default' => false, 'message' => 'This number belongs to more than one member. Please contact the church office.'];
    }
    return ['user' => null, 'default' => false, 'message' => null];
}

/** The sign-in row for one user, or null when the account is not active. */
function login_account(mysqli $conn, int $userId): ?array
{
    $username = (string)(login_rows($conn, 'SELECT username FROM users WHERE id=?', 'i', [$userId])[0]['username'] ?? '');
    foreach (login_candidates($conn, $username) as $user) if ((int)$user['id'] === $userId) return $user;
    return null;
}

/** Whether $password is this user's current password, counting the starting password while it is still allowed. */
function login_is_current_password(mysqli $conn, int $userId, string $password): bool
{
    $user = login_account($conn, $userId);
    return $user && (password_verify($password, (string)$user['password']) || login_needs_phone($conn, $userId, $password));
}

/** True when the starting password was used by a member who must confirm their phone number before replacing it. */
function login_needs_phone(mysqli $conn, int $userId, string $password): bool
{
    if ($password !== LOGIN_DEFAULT_PASSWORD) return false;
    $user = login_account($conn, $userId);
    return $user && login_default_allowed($conn, $user);
}

const LOGIN_PHONE_MISMATCH = 'This is not the phone number the church has for you. Check it and try again, or ask the church office to update your number.';

/** Failed phone checks are counted like failed sign-ins, under this name. */
function login_phone_key(int $userId): string
{
    return 'phone:' . $userId;
}

/** Phone numbers in a text, as their last nine digits, so 0772 123456 and +256772123456 are the same. */
function login_phone_numbers(string $text): array
{
    $numbers = [];
    foreach (preg_split('~[/,;&|]|\bor\b|\band\b~i', $text) ?: [] as $part) {
        $digits = (string)preg_replace('/\D+/', '', $part);
        if (strlen($digits) >= 9) $numbers[] = substr($digits, -9);
    }
    return $numbers;
}

/** True when $phone is a number on the member's record. False when the church has no number for them. */
function login_phone_matches(mysqli $conn, int $userId, string $phone): bool
{
    $typed = login_phone_numbers($phone);
    if (count($typed) !== 1) return false;
    $row = login_rows($conn, 'SELECT phone FROM members WHERE user_id=? ORDER BY id LIMIT 1', 'i', [$userId])[0] ?? null;
    return $row !== null && in_array($typed[0], login_phone_numbers((string)$row['phone']), true);
}

function login_must_change(mysqli $conn, int $userId): bool
{
    if (!login_has_column($conn, 'users', 'must_change_password')) return false;
    return (int)(login_rows($conn, 'SELECT must_change_password FROM users WHERE id=?', 'i', [$userId])[0]['must_change_password'] ?? 0) === 1;
}

/** Makes the account create its own password next. Throws when that cannot be recorded, so the sign-in stops. */
function login_require_change(mysqli $conn, int $userId): void
{
    if (!login_has_column($conn, 'users', 'must_change_password')) throw new RuntimeException('users.must_change_password is missing.');
    $stmt = $conn->prepare('UPDATE users SET must_change_password=1 WHERE id=?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
}
