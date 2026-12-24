<?php
declare(strict_types=1);

/*
 * Shared support for the member pledge number and service attended fields.
 * Used by the admin members module, public self-registration and the member portal.
 */

function member_fields_column_exists(mysqli $conn, string $table, string $column): bool
{
    $stmt = $conn->prepare("SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $stmt->bind_param('ss', $table, $column); $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
    return (int)($row['c'] ?? 0) > 0;
}

/** Submitted full name, falling back to first_name/last_name (e.g. older CSV files). */
function member_full_name(array $data): string
{
    $full = trim((string)($data['full_name'] ?? ''));
    if ($full === '') $full = trim((string)($data['first_name'] ?? '') . ' ' . (string)($data['last_name'] ?? ''));
    return (string)preg_replace('/\s+/', ' ', $full);
}

/**
 * Add members.pledge_no / members.service_attended when missing.
 * Call this before opening a transaction: ALTER TABLE implicitly commits.
 */
function member_fields_ensure(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    $ok = true;
    $defs = [
        'pledge_no'        => "ALTER TABLE members ADD COLUMN pledge_no VARCHAR(50) NULL AFTER member_no",
        'service_attended' => "ALTER TABLE members ADD COLUMN service_attended VARCHAR(120) NULL"
            . (member_fields_column_exists($conn, 'members', 'church_zone_id') ? ' AFTER church_zone_id' : ''),
    ];
    foreach ($defs as $col => $sql) {
        if (member_fields_column_exists($conn, 'members', $col)) continue;
        try { if (!$conn->query($sql)) $ok = false; }
        catch (Throwable $e) { $ok = false; error_log("Could not add members.$col: " . $e->getMessage()); }
    }
    if ($ok) member_fields_fix_service_names($conn);
    return $ready = $ok;
}

/**
 * The service name to save and show: "1", "1st", "service 1" or "first" become "First Service",
 * and so on up to the fifth. Anything else is kept as typed (trimmed).
 */
function member_service_name(?string $value): string
{
    $value = trim((string)preg_replace('/\s+/', ' ', (string)$value));
    $names = [1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth', 5 => 'Fifth'];
    if (preg_match('/^(?:service|svc)\.?\s*(?:no\.?\s*)?([1-5])$/i', $value, $m)
        || preg_match('/^([1-5])(?:st|nd|rd|th)?\.?(?:\s*service)?$/i', $value, $m)) {
        return $names[(int)$m[1]] . ' Service';
    }
    if (preg_match('/^(first|second|third|fourth|fifth)(?:\s*service)?$/i', $value, $m)) {
        return ucfirst(strtolower($m[1])) . ' Service';
    }
    return $value;
}

/** Rewrites saved services such as "1" to "First Service" so lists and filters see one name. */
function member_fields_fix_service_names(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $res = $conn->query("SELECT DISTINCT service_attended s FROM members WHERE TRIM(COALESCE(service_attended,''))<>''");
        $stmt = null;
        while ($res && $row = $res->fetch_row()) {
            $old = (string)$row[0];
            $new = member_service_name($old);
            if ($new === $old) continue;
            $stmt ??= $conn->prepare('UPDATE members SET service_attended=? WHERE service_attended=?');
            if (!$stmt) return;
            $stmt->bind_param('ss', $new, $old);
            $stmt->execute();
        }
        if ($stmt) $stmt->close();
    } catch (Throwable $e) {
        error_log('Could not tidy members.service_attended: ' . $e->getMessage());
    }
}

/**
 * Service choices: common defaults, service types recorded under Church Services,
 * and values already assigned to members.
 */
function member_fields_service_options(mysqli $conn): array
{
    $opts = ['First Service', 'Second Service', 'Third Service', 'Youth Service', 'Sunday School'];
    $queries = [];
    if (member_fields_column_exists($conn, 'church_services', 'service_type'))
        $queries[] = "SELECT DISTINCT TRIM(service_type) s FROM church_services WHERE TRIM(COALESCE(service_type,''))<>''";
    if (member_fields_ensure($conn))
        $queries[] = "SELECT DISTINCT TRIM(service_attended) s FROM members WHERE TRIM(COALESCE(service_attended,''))<>''";
    foreach ($queries as $sql) {
        $r = $conn->query($sql);
        if ($r) while ($x = $r->fetch_assoc()) $opts[] = (string)$x['s'];
    }
    $seen = []; $out = [];
    foreach ($opts as $o) {
        $o = member_service_name($o);
        if ($o === '') continue;
        $k = strtolower($o);
        if (isset($seen[$k])) continue;
        $seen[$k] = true; $out[] = $o;
    }
    return $out;
}

function member_fields_pledge_taken(mysqli $conn, string $pledgeNo, int $excludeMemberId = 0): bool
{
    if ($pledgeNo === '') return false;
    $stmt = $conn->prepare("SELECT id FROM members WHERE pledge_no=? AND id<>? LIMIT 1");
    $stmt->bind_param('si', $pledgeNo, $excludeMemberId); $stmt->execute();
    $found = (bool)$stmt->get_result()->fetch_assoc(); $stmt->close();
    return $found;
}

/**
 * Church zone choices as [['id'=>int,'name'=>string], ...], empty when members have no zone column
 * or no zone table exists. Used by filters (e.g. pledges by zone).
 */
function member_fields_zone_options(mysqli $conn): array
{
    if (!member_fields_column_exists($conn, 'members', 'church_zone_id')) return [];
    foreach (['church_zones', 'zones'] as $table) {
        $r = $conn->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'");
        if (!$r || (int)$r->fetch_row()[0] === 0) continue;
        foreach (['zone_name', 'name', 'title'] as $col) {
            if (!member_fields_column_exists($conn, $table, $col)) continue;
            $out = [];
            $res = $conn->query("SELECT id, `$col` AS name FROM `$table` ORDER BY `$col`");
            if ($res) while ($z = $res->fetch_assoc()) $out[] = ['id' => (int)$z['id'], 'name' => (string)$z['name']];
            return $out;
        }
    }
    return [];
}

/**
 * Free pledge numbers counting up from $start ("P-050" gives P-050, P-051 ...), skipping any already used by a
 * member or a pledge. With no $start, it carries on from the highest number in the style most members have.
 * Empty when $start does not end in a number.
 */
function member_fields_next_pledge_numbers(mysqli $conn, string $start, int $count): array
{
    $used = []; $styles = [];
    $res = $conn->query("SELECT pledge_no FROM members WHERE TRIM(COALESCE(pledge_no,''))<>''");
    while ($res && $row = $res->fetch_row()) {
        $no = trim((string)$row[0]);
        $used[member_fields_pledge_key($no)] = true;
        if (preg_match('/^(.*?)(\d{1,9})$/', $no, $m)) $styles[$m[1]][] = $m[2];
    }
    if (member_fields_column_exists($conn, 'pledges', 'pledge_no')) {
        $res = $conn->query("SELECT DISTINCT pledge_no FROM pledges WHERE TRIM(COALESCE(pledge_no,''))<>''");
        while ($res && $row = $res->fetch_row()) $used[member_fields_pledge_key((string)$row[0])] = true;
    }
    $start = trim($start);
    if ($start === '') {
        uasort($styles, fn($a, $b) => count($b) <=> count($a));
        $prefix = (string)(array_key_first($styles) ?? 'P-');
        $numbers = $styles[$prefix] ?? ['000'];
        $next = max(array_map('intval', $numbers)) + 1;
        $width = max(array_map('strlen', $numbers));
    } elseif (preg_match('/^(.*?)(\d{1,9})$/', $start, $m)) {
        [$prefix, $next, $width] = [$m[1], (int)$m[2], strlen($m[2])];
    } else {
        return [];
    }
    for ($out = []; count($out) < $count; $next++) {
        $no = $prefix . str_pad((string)$next, $width, '0', STR_PAD_LEFT);
        if (!isset($used[member_fields_pledge_key($no)])) $out[] = $no;
    }
    return $out;
}

/** Pledge number key for comparing: lower-case letters/digits only, leading zeros dropped ("P-007" -> "p7"). */
function member_fields_pledge_key(string $v): string
{
    $k = preg_replace('/[^a-z0-9]/', '', strtolower($v)) ?? '';
    return preg_replace_callback('/\d+/', fn($m) => ltrim($m[0], '0') === '' ? '0' : ltrim($m[0], '0'), $k) ?? '';
}

/**
 * When a search looks like a pledge number (e.g. "12", "P-012", "p 12"), the ids of members whose
 * pledge number is exactly that number, so the list shows only them instead of every member whose
 * pledge no, phone or member no merely contains the digits. Null when it is not a pledge number
 * search or nobody has that pledge number (the normal text search is used then).
 */
function member_fields_pledge_search_ids(mysqli $conn, string $search): ?array
{
    $search = trim($search);
    if (!preg_match('/^[a-z]{0,4}[-\/ ]?\d+$/i', $search) || !member_fields_column_exists($conn, 'members', 'pledge_no')) return null;
    $key = member_fields_pledge_key($search);
    $digits = preg_replace('/\D/', '', $search);
    $digitKey = member_fields_pledge_key($digits);
    $stmt = $conn->prepare("SELECT id, pledge_no FROM members WHERE pledge_no LIKE ?");
    $like = '%' . ltrim($digits, '0') . '%';
    $stmt->bind_param('s', $like); $stmt->execute();
    $res = $stmt->get_result();
    $exact = []; $byNumber = [];
    while ($r = $res->fetch_assoc()) {
        $pn = (string)$r['pledge_no'];
        if (member_fields_pledge_key($pn) === $key) $exact[] = (int)$r['id'];
        elseif (member_fields_pledge_key(preg_replace('/\D/', '', $pn) ?? '') === $digitKey) $byNumber[] = (int)$r['id'];
    }
    $stmt->close();
    // "12" also finds "P-012"; "P-12" only finds pledge numbers with the same prefix unless none exist.
    $ids = $exact ?: $byNumber;
    return $ids ?: null;
}
