<?php
declare(strict_types=1);

/*
 * Names of website users for lists such as Counted By / Witnessed By on the offertory page.
 * Some logins have a pledge or member number saved as their full name; the real name then comes
 * from the member record.
 */

/** True when $name is a pledge or member number ("382", "P-012", "MEM-0043", "- No 489") rather than a person's name. */
function user_name_is_number(string $name): bool
{
    $name = preg_replace('/\s+|^[^a-z0-9]+/i', '', $name) ?? '';
    return (bool)preg_match('~^(?:[a-z]{0,3}[-/]?|[a-z]{4,8}[-/])\d+(?:[-/]\d+)*$~i', $name);
}

/** Number key for comparing: lower-case letters and digits, leading zeros dropped ("P-007" -> "p7"). */
function user_name_key(string $value): string
{
    $key = preg_replace('/[^a-z0-9]/', '', strtolower($value)) ?? '';
    return preg_replace_callback('/\d+/', fn($m) => ltrim($m[0], '0') ?: '0', $key) ?? '';
}

/** Member names by login id, login name, pledge number and member number, loaded once per request. */
function user_name_directory(mysqli $conn): array
{
    static $dir = null;
    if ($dir !== null) return $dir;
    $dir = ['user' => [], 'login' => [], 'pledge' => [], 'digits' => [], 'member' => []];
    $has = $conn->query("SHOW COLUMNS FROM members LIKE 'pledge_no'");
    $pledge = $has && $has->num_rows > 0 ? 'm.pledge_no' : "''";
    $res = $conn->query("SELECT m.user_id, m.member_no, $pledge AS pledge_no, m.full_name, u.full_name AS login_name
        FROM members m LEFT JOIN users u ON u.id=m.user_id ORDER BY m.id");
    while ($res && $m = $res->fetch_assoc()) {
        $name = trim((string)$m['full_name']);
        if ($name === '' || user_name_is_number($name)) continue;
        if ((int)$m['user_id'] > 0) $dir['user'][(int)$m['user_id']][$name] = true;
        $login = trim((string)$m['login_name']);
        if (user_name_is_number($login)) $dir['login'][strtolower($login)][$name] = true;
        $pledgeNo = trim((string)$m['pledge_no']);
        if ($pledgeNo !== '') {
            $dir['pledge'][user_name_key($pledgeNo)][$name] = true;
            $digits = preg_replace('/\D/', '', $pledgeNo) ?? '';
            if ($digits !== '') $dir['digits'][user_name_key($digits)][$name] = true;
        }
        $memberNo = trim((string)$m['member_no']);
        if ($memberNo !== '') $dir['member'][user_name_key($memberNo)][$name] = true;
    }
    return $dir;
}

/**
 * The person's name for a login name or a saved Counted By / Witnessed By value. A number gives the
 * member's name: the member linked to the login, else the only member with that pledge or member number.
 * Null when the number belongs to nobody or to more than one person.
 */
function user_real_name(mysqli $conn, string $name, int $userId = 0): ?string
{
    $name = trim($name);
    if ($name === '') return null;
    if (!user_name_is_number($name)) return $name;
    $dir = user_name_directory($conn);
    $key = user_name_key($name);
    $matches = [
        $dir['user'][$userId] ?? [],
        $dir['login'][strtolower($name)] ?? [],
        $dir['pledge'][$key] ?? [],
        ctype_digit($key) ? ($dir['digits'][$key] ?? []) : [],
        $dir['member'][$key] ?? [],
    ];
    foreach ($matches as $names) {
        if ($names) return count($names) === 1 ? (string)array_key_first($names) : null;
    }
    return null;
}

/** Website users as [['id'=>int,'full_name'=>string], ...] by name, without repeats or logins whose name is not known. */
function user_name_options(mysqli $conn): array
{
    $users = [];
    $res = $conn->query('SELECT id, full_name FROM users ORDER BY id');
    while ($res && $u = $res->fetch_assoc()) {
        $name = user_real_name($conn, (string)$u['full_name'], (int)$u['id']);
        if ($name !== null) $users[strtolower($name)] ??= ['id' => (int)$u['id'], 'full_name' => $name];
    }
    ksort($users, SORT_STRING);
    return array_values($users);
}

/** An offertory row with names in place of numbers; a number that cannot be matched is left as saved. */
function offertory_with_names(mysqli $conn, array $row): array
{
    foreach (['counted_by', 'witnessed_by'] as $field) {
        if (isset($row[$field])) $row[$field] = user_real_name($conn, (string)$row[$field]) ?? $row[$field];
    }
    // Recorded By is the login that saved the entry, so its linked member is known from the id.
    if (isset($row['recorded_by_name'])) {
        $row['recorded_by_name'] = user_real_name($conn, (string)$row['recorded_by_name'], (int)($row['recorded_by'] ?? 0)) ?? $row['recorded_by_name'];
    }
    return $row;
}
