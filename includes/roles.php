<?php
declare(strict_types=1);

/*
 * Roles a website user can have. The built-in roles are always there; administrators can add more
 * on Users > Permissions, and those are kept in app_roles. Roles already saved on users count too.
 */

const APP_BUILT_IN_ROLES = ['admin', 'secretary', 'treasurer', 'youth_leader', 'member'];

function app_roles_ensure_table(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $conn->query("CREATE TABLE IF NOT EXISTS app_roles (
        id INT AUTO_INCREMENT PRIMARY KEY,
        role_key VARCHAR(50) NOT NULL UNIQUE,
        role_name VARCHAR(100) NOT NULL,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** "Church Warden" -> "church_warden"; '' when nothing usable is left. */
function app_role_key(string $name): string
{
    $key = strtolower(trim($name));
    $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?? '';
    return substr(trim($key, '_'), 0, 50);
}

function app_role_label(string $role): string
{
    return ucwords(str_replace(['_', '-'], ' ', $role));
}

/** All role keys => labels, sorted by label. */
function app_roles(mysqli $conn): array
{
    app_roles_ensure_table($conn);
    $roles = [];
    foreach (APP_BUILT_IN_ROLES as $role) $roles[$role] = app_role_label($role);
    $res = $conn->query('SELECT role_key, role_name FROM app_roles ORDER BY role_name');
    while ($res && $row = $res->fetch_assoc()) {
        $key = strtolower(trim((string)$row['role_key']));
        if ($key !== '') $roles[$key] = trim((string)$row['role_name']) ?: app_role_label($key);
    }
    $res = $conn->query("SELECT DISTINCT LOWER(TRIM(role)) AS role FROM users WHERE role IS NOT NULL AND TRIM(role) <> ''");
    while ($res && $row = $res->fetch_assoc()) {
        $key = (string)$row['role'];
        $roles[$key] ??= app_role_label($key);
    }
    asort($roles, SORT_NATURAL | SORT_FLAG_CASE);
    return $roles;
}

/**
 * Saves a new role. Returns its key. Throws when the name is empty or the role already exists.
 * If users.role is an ENUM it becomes VARCHAR(50) so users can be given the new role.
 */
function app_role_create(mysqli $conn, string $name, int $createdBy = 0): string
{
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
    $key = app_role_key($name);
    if ($key === '' || strlen($name) > 100) throw new InvalidArgumentException('Enter a role name of up to 100 letters or numbers.');
    if (array_key_exists($key, app_roles($conn))) throw new InvalidArgumentException('The role "' . $name . '" already exists.');

    $col = $conn->query("SHOW COLUMNS FROM users LIKE 'role'");
    $type = $col ? strtolower((string)($col->fetch_assoc()['Type'] ?? '')) : '';
    if (str_starts_with($type, 'enum(')) {
        if (!$conn->query("ALTER TABLE users MODIFY role VARCHAR(50) NULL")) throw new RuntimeException('Could not allow new roles on users: ' . $conn->error);
    }

    $by = $createdBy > 0 ? $createdBy : null;
    $stmt = $conn->prepare('INSERT INTO app_roles (role_key, role_name, created_by) VALUES (?, ?, ?)');
    if (!$stmt) throw new RuntimeException($conn->error);
    $stmt->bind_param('ssi', $key, $name, $by);
    if (!$stmt->execute()) throw new RuntimeException($stmt->error);
    $stmt->close();
    return $key;
}
