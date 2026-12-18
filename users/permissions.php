<?php
declare(strict_types=1);

$pageTitle = 'Role and User Permissions';
require_once __DIR__ . '/../includes/header.php';
require_permission('users.manage');

/**
 * Role and user permission management.
 *
 * Administrators may select:
 *  - one or many users;
 *  - one or many roles;
 *  - one or many permissions.
 *
 * The same selected permissions are saved for every selected user and role.
 */

if (empty($_SESSION['permissions_csrf'])) {
    $_SESSION['permissions_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = (string) $_SESSION['permissions_csrf'];

function permissionIntIds(array $values): array
{
    $ids = [];

    foreach ($values as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id !== false && $id > 0) {
            $ids[$id] = $id;
        }
    }

    return array_values($ids);
}

function permissionRoles(array $values, array $allowedRoles): array
{
    $roles = [];

    foreach ($values as $value) {
        $role = strtolower(trim((string) $value));
        if ($role !== '' && in_array($role, $allowedRoles, true)) {
            $roles[$role] = $role;
        }
    }

    return array_values($roles);
}

function permissionPlaceholders(int $count): string
{
    return implode(',', array_fill(0, $count, '?'));
}

function permissionBind(mysqli_stmt $stmt, string $types, array $values): void
{
    $refs = [];
    $refs[] = $types;

    foreach ($values as $key => $value) {
        $refs[] = &$values[$key];
    }

    call_user_func_array([$stmt, 'bind_param'], $refs);
}

function permissionRedirect(array $userIds, array $roles): never
{
    $query = [];

    foreach ($userIds as $userId) {
        $query[] = 'user_ids[]=' . rawurlencode((string) $userId);
    }

    foreach ($roles as $role) {
        $query[] = 'roles[]=' . rawurlencode($role);
    }

    $url = BASE_URL . 'users/permissions.php';
    if ($query !== []) {
        $url .= '?' . implode('&', $query);
    }

    redirect($url);
}

// Built-in roles, roles added on this page (app_roles) and roles already saved on users.
require_once __DIR__ . '/../includes/roles.php';
$roleLabels = app_roles($conn);
$knownRoles = array_keys($roleLabels);
$customRoles = app_custom_roles($conn);

// Permissions added on this page are marked custom: only those can be deleted, because the
// built-in ones are checked by the website's code.
$permissionColumns = [];
$permissionColumnResult = $conn->query('SHOW COLUMNS FROM permissions');
while ($permissionColumnResult && $columnRow = $permissionColumnResult->fetch_assoc()) {
    $permissionColumns[$columnRow['Field']] = true;
}
if ($permissionColumns !== [] && !isset($permissionColumns['is_custom'])) {
    try {
        if ($conn->query('ALTER TABLE permissions ADD COLUMN is_custom TINYINT(1) NOT NULL DEFAULT 0')) {
            $permissionColumns['is_custom'] = true;
        }
    } catch (Throwable $ignored) {
    }
}
$hasCustomFlag = isset($permissionColumns['is_custom']);

$selectedUserIds = permissionIntIds((array) ($_GET['user_ids'] ?? []));
$selectedRoles   = permissionRoles((array) ($_GET['roles'] ?? []), $knownRoles);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrfToken, $postedToken)) {
        setFlash('The form session expired. Refresh the page and try again.', 'danger');
        permissionRedirect([], []);
    }

    $formAction = (string) ($_POST['form_action'] ?? 'save');

    // Popup forms send back the users and roles on screen, so the page reopens as it was.
    $keepUserIds = permissionIntIds((array) ($_POST['keep_user_ids'] ?? []));
    $keepRoles   = permissionRoles((array) ($_POST['keep_roles'] ?? []), $knownRoles);

    if ($formAction === 'edit_role') {
        $roleKey = strtolower(trim((string) ($_POST['role_key'] ?? '')));
        try {
            app_role_rename($conn, $roleKey, (string) ($_POST['role_name'] ?? ''));
            setFlash('Role renamed to "' . h(trim((string) $_POST['role_name'])) . '".', 'success');
        } catch (Throwable $exception) {
            setFlash('The role was not renamed: ' . h($exception->getMessage()), 'danger');
        }
        permissionRedirect($keepUserIds, $keepRoles);
    }

    if ($formAction === 'delete_role') {
        $roleKey = strtolower(trim((string) ($_POST['role_key'] ?? '')));
        try {
            $roleName = $roleLabels[$roleKey] ?? $roleKey;
            app_role_delete($conn, $roleKey);
            setFlash('Role "' . h($roleName) . '" deleted.', 'success');
            $keepRoles = array_values(array_diff($keepRoles, [$roleKey]));
        } catch (Throwable $exception) {
            setFlash('The role was not deleted: ' . h($exception->getMessage()), 'danger');
        }
        permissionRedirect($keepUserIds, $keepRoles);
    }

    if ($formAction === 'edit_permission' || $formAction === 'delete_permission') {
        $permissionId = (int) ($_POST['permission_id'] ?? 0);
        $find = $conn->prepare('SELECT * FROM permissions WHERE id = ? LIMIT 1');
        $find->bind_param('i', $permissionId);
        $find->execute();
        $existingPermission = $find->get_result()->fetch_assoc();
        $find->close();
        if (!$existingPermission) {
            setFlash('That permission no longer exists.', 'danger');
            permissionRedirect($keepUserIds, $keepRoles);
        }

        if ($formAction === 'edit_permission') {
            $permName   = trim(preg_replace('/\s+/', ' ', (string) ($_POST['permission_name'] ?? '')) ?? '');
            $permModule = trim(preg_replace('/\s+/', ' ', (string) ($_POST['module_name'] ?? '')) ?? '') ?: 'Other';
            if ($permName === '' || strlen($permName) > 150 || strlen($permModule) > 100) {
                setFlash('Enter a permission name (up to 150 characters) and a module (up to 100).', 'danger');
                permissionRedirect($keepUserIds, $keepRoles);
            }
            $update = $conn->prepare('UPDATE permissions SET permission_name = ?, module_name = ? WHERE id = ?');
            $update->bind_param('ssi', $permName, $permModule, $permissionId);
            $update->execute();
            $update->close();
            setFlash('Permission "' . h($permName) . '" updated.', 'success');
            permissionRedirect($keepUserIds, $keepRoles);
        }

        if (!$hasCustomFlag || (int) ($existingPermission['is_custom'] ?? 0) !== 1) {
            setFlash('Built-in permissions cannot be deleted, because the website checks them. Untick it instead.', 'danger');
            permissionRedirect($keepUserIds, $keepRoles);
        }
        try {
            $conn->begin_transaction();
            foreach (['DELETE FROM role_permissions WHERE permission_id = ?', 'DELETE FROM user_permissions WHERE permission_id = ?', 'DELETE FROM permissions WHERE id = ?'] as $sql) {
                $delete = $conn->prepare($sql);
                $delete->bind_param('i', $permissionId);
                if (!$delete->execute()) {
                    throw new RuntimeException($delete->error);
                }
                $delete->close();
            }
            $conn->commit();
            setFlash('Permission "' . h((string) $existingPermission['permission_name']) . '" deleted.', 'success');
        } catch (Throwable $exception) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            setFlash('The permission was not deleted: ' . h($exception->getMessage()), 'danger');
        }
        permissionRedirect($keepUserIds, $keepRoles);
    }

    if ($formAction === 'add_role') {
        try {
            $newRole = app_role_create($conn, (string) ($_POST['role_name'] ?? ''), (int) ($_SESSION['user_id'] ?? 0));
            setFlash('Role "' . h(app_roles($conn)[$newRole] ?? $newRole) . '" added. Tick its permissions below and save.', 'success');
            permissionRedirect([], [$newRole]);
        } catch (Throwable $exception) {
            setFlash('The role was not added: ' . h($exception->getMessage()), 'danger');
            permissionRedirect($keepUserIds, $keepRoles);
        }
    }

    if ($formAction === 'add_permission') {
        $permName   = trim(preg_replace('/\s+/', ' ', (string) ($_POST['permission_name'] ?? '')) ?? '');
        $permModule = trim(preg_replace('/\s+/', ' ', (string) ($_POST['module_name'] ?? '')) ?? '') ?: 'Other';
        $permKey    = strtolower(trim((string) ($_POST['permission_key'] ?? '')));
        if ($permKey === '') {
            $permKey = app_role_key($permModule) . '.' . app_role_key($permName);
        }
        $grantRoles = permissionRoles((array) ($_POST['grant_roles'] ?? []), $knownRoles);

        if ($permName === '' || strlen($permName) > 150 || strlen($permModule) > 100) {
            setFlash('Enter a permission name (up to 150 characters) and a module (up to 100).', 'danger');
            permissionRedirect($keepUserIds, $keepRoles);
        }
        if (!preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $permKey) || strlen($permKey) > 100) {
            setFlash('The permission key must look like module.action, using small letters, numbers and underscores.', 'danger');
            permissionRedirect($keepUserIds, $keepRoles);
        }

        try {
            $check = $conn->prepare('SELECT id FROM permissions WHERE permission_key = ? LIMIT 1');
            $check->bind_param('s', $permKey);
            $check->execute();
            $exists = $check->get_result()->fetch_row();
            $check->close();
            if ($exists) {
                throw new RuntimeException('a permission with the key ' . $permKey . ' already exists.');
            }

            $conn->begin_transaction();
            $insert = $conn->prepare(
                $hasCustomFlag
                    ? 'INSERT INTO permissions (permission_key, permission_name, module_name, is_custom) VALUES (?, ?, ?, 1)'
                    : 'INSERT INTO permissions (permission_key, permission_name, module_name) VALUES (?, ?, ?)'
            );
            if (!$insert) {
                throw new RuntimeException($conn->error);
            }
            $insert->bind_param('sss', $permKey, $permName, $permModule);
            if (!$insert->execute()) {
                throw new RuntimeException($insert->error);
            }
            $newPermissionId = (int) $insert->insert_id;
            $insert->close();

            if ($grantRoles !== []) {
                $grant = $conn->prepare(
                    'INSERT INTO role_permissions (role, permission_id, allowed) VALUES (?, ?, 1)
                     ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)'
                );
                foreach ($grantRoles as $role) {
                    $grant->bind_param('si', $role, $newPermissionId);
                    if (!$grant->execute()) {
                        throw new RuntimeException($grant->error);
                    }
                }
                $grant->close();
            }
            $conn->commit();

            setFlash(
                'Permission "' . h($permName) . '" (' . h($permKey) . ') added'
                . ($grantRoles !== [] ? ' and given to ' . count($grantRoles) . ' role(s)' : '') . '.',
                'success'
            );
            permissionRedirect($keepUserIds, $grantRoles !== [] ? $grantRoles : $keepRoles);
        } catch (Throwable $exception) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            setFlash('The permission was not added: ' . h($exception->getMessage()), 'danger');
            permissionRedirect($keepUserIds, $keepRoles);
        }
    }

    $selectedUserIds = permissionIntIds((array) ($_POST['user_ids'] ?? []));
    $selectedRoles   = permissionRoles((array) ($_POST['roles'] ?? []), $knownRoles);
    $permissionIds   = permissionIntIds((array) ($_POST['permissions'] ?? []));

    if ($selectedUserIds === [] && $selectedRoles === []) {
        setFlash('Select at least one user or one role before saving permissions.', 'danger');
        permissionRedirect([], []);
    }

    // Keep only permission IDs that really exist.
    if ($permissionIds !== []) {
        $placeholders = permissionPlaceholders(count($permissionIds));
        $stmt = $conn->prepare("SELECT id FROM permissions WHERE id IN ($placeholders)");

        if (!$stmt) {
            setFlash('Permissions could not be validated: ' . $conn->error, 'danger');
            permissionRedirect($selectedUserIds, $selectedRoles);
        }

        permissionBind($stmt, str_repeat('i', count($permissionIds)), $permissionIds);
        $stmt->execute();
        $validResult = $stmt->get_result();
        $validPermissionIds = [];

        while ($row = $validResult->fetch_assoc()) {
            $validPermissionIds[] = (int) $row['id'];
        }

        $stmt->close();
        $permissionIds = $validPermissionIds;
    }

    try {
        $conn->begin_transaction();

        if ($selectedUserIds !== []) {
            $deleteUser = $conn->prepare('DELETE FROM user_permissions WHERE user_id = ?');
            $insertUser = $conn->prepare(
                'INSERT INTO user_permissions (user_id, permission_id, allowed)
                 VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)'
            );

            if (!$deleteUser || !$insertUser) {
                throw new RuntimeException($conn->error);
            }

            foreach ($selectedUserIds as $userId) {
                $deleteUser->bind_param('i', $userId);
                if (!$deleteUser->execute()) {
                    throw new RuntimeException($deleteUser->error);
                }

                foreach ($permissionIds as $permissionId) {
                    $insertUser->bind_param('ii', $userId, $permissionId);
                    if (!$insertUser->execute()) {
                        throw new RuntimeException($insertUser->error);
                    }
                }
            }

            $deleteUser->close();
            $insertUser->close();
        }

        if ($selectedRoles !== []) {
            $deleteRole = $conn->prepare('DELETE FROM role_permissions WHERE role = ?');
            $insertRole = $conn->prepare(
                'INSERT INTO role_permissions (role, permission_id, allowed)
                 VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)'
            );

            if (!$deleteRole || !$insertRole) {
                throw new RuntimeException($conn->error);
            }

            foreach ($selectedRoles as $role) {
                // Admin still has full access in access.php, but its saved selections
                // are retained here so the permissions page accurately displays them.
                $deleteRole->bind_param('s', $role);
                if (!$deleteRole->execute()) {
                    throw new RuntimeException($deleteRole->error);
                }

                foreach ($permissionIds as $permissionId) {
                    $insertRole->bind_param('si', $role, $permissionId);
                    if (!$insertRole->execute()) {
                        throw new RuntimeException($insertRole->error);
                    }
                }
            }

            $deleteRole->close();
            $insertRole->close();
        }

        $conn->commit();

        $targetParts = [];
        if ($selectedUserIds !== []) {
            $targetParts[] = count($selectedUserIds) . ' user(s)';
        }
        if ($selectedRoles !== []) {
            $targetParts[] = count($selectedRoles) . ' role(s)';
        }

        setFlash(
            'Permissions saved successfully for ' . implode(' and ', $targetParts) . '. '
            . count($permissionIds) . ' permission(s) are assigned.',
            'success'
        );
    } catch (Throwable $exception) {
        $conn->rollback();
        setFlash('Permissions were not saved: ' . $exception->getMessage(), 'danger');
    }

    // PRG redirect retains selected users and roles. The saved permissions are
    // then reloaded from the database and remain checked after saving.
    permissionRedirect($selectedUserIds, $selectedRoles);
}

$users = [];
$userResult = $conn->query(
    "SELECT id, full_name, username, LOWER(TRIM(role)) AS role, status
     FROM users
     ORDER BY role, full_name, username"
);

if ($userResult) {
    while ($row = $userResult->fetch_assoc()) {
        $users[] = $row;
    }
}

$permissions = [];
$permissionResult = $conn->query(
    'SELECT id, permission_key, permission_name, module_name' . ($hasCustomFlag ? ', is_custom' : ', 0 AS is_custom') . '
     FROM permissions
     ORDER BY module_name, permission_name'
);

if ($permissionResult) {
    while ($row = $permissionResult->fetch_assoc()) {
        $permissions[] = $row;
    }
}

$targetPermissionCounts = [];
$totalTargets = count($selectedUserIds) + count($selectedRoles);

if ($selectedUserIds !== []) {
    $placeholders = permissionPlaceholders(count($selectedUserIds));
    $stmt = $conn->prepare(
        "SELECT permission_id, COUNT(DISTINCT user_id) AS assigned_count
         FROM user_permissions
         WHERE allowed = 1 AND user_id IN ($placeholders)
         GROUP BY permission_id"
    );

    if ($stmt) {
        permissionBind($stmt, str_repeat('i', count($selectedUserIds)), $selectedUserIds);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $permissionId = (int) $row['permission_id'];
            $targetPermissionCounts[$permissionId] =
                ($targetPermissionCounts[$permissionId] ?? 0) + (int) $row['assigned_count'];
        }

        $stmt->close();
    }
}

if ($selectedRoles !== []) {
    $placeholders = permissionPlaceholders(count($selectedRoles));
    $stmt = $conn->prepare(
        "SELECT permission_id, COUNT(DISTINCT role) AS assigned_count
         FROM role_permissions
         WHERE allowed = 1 AND role IN ($placeholders)
         GROUP BY permission_id"
    );

    if ($stmt) {
        permissionBind($stmt, str_repeat('s', count($selectedRoles)), $selectedRoles);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $permissionId = (int) $row['permission_id'];
            $targetPermissionCounts[$permissionId] =
                ($targetPermissionCounts[$permissionId] ?? 0) + (int) $row['assigned_count'];
        }

        $stmt->close();
    }
}

// Hidden fields that bring the page back to the same users and roles after a popup is saved.
$keepFieldsHtml = '<input type="hidden" name="csrf_token" value="' . h($csrfToken) . '">';
foreach ($selectedUserIds as $keepId) {
    $keepFieldsHtml .= '<input type="hidden" name="keep_user_ids[]" value="' . (int) $keepId . '">';
}
foreach ($selectedRoles as $keepRole) {
    $keepFieldsHtml .= '<input type="hidden" name="keep_roles[]" value="' . h($keepRole) . '">';
}

$permissionsByModule = [];
foreach ($permissions as $permission) {
    $module = trim((string) ($permission['module_name'] ?? 'Other')) ?: 'Other';
    $permissionsByModule[$module][] = $permission;
}
?>

<?php include __DIR__ . '/../includes/sidebar.php'; ?>

<div class="main-content">
    <?php include __DIR__ . '/../includes/topbar.php'; ?>

    <div class="content-wrapper permissions-page">
        <?= showFlash() ?>

        <div class="card">
                <div class="card-header permission-page-header">
                <div class="permission-heading-icon"><i class="fas fa-shield-halved"></i></div>
                <div class="permission-heading-copy">
                    <h3>Access &amp; Permissions</h3>
                    <small>Choose users or roles, review their current access, then save permission changes.</small>
                </div>
                <span class="permission-header-badge"><i class="fas fa-lock"></i> Administrator control</span>
            </div>

            <div class="card-body">
                <form method="get" id="targetSelectionForm">
                    <div class="permission-target-grid">
                        <div class="permission-target-card">
                            <div class="permission-target-head">
                                <strong>Users</strong>
                                <span>
                                    <button type="button" class="permission-link-btn" data-check-all="users">All shown</button>
                                    <button type="button" class="permission-link-btn" data-check-none="users">None</button>
                                </span>
                            </div>
                            <input
                                type="search"
                                id="userSearch"
                                class="form-control permission-search"
                                placeholder="Search users..."
                                autocomplete="off"
                            >
                            <div class="permission-check-list" id="userChecks" data-group="users">
                                <?php foreach ($users as $user): ?>
                                    <?php
                                    $userId = (int) $user['id'];
                                    $userRole = (string) ($user['role'] ?? '');
                                    $label = trim((string) ($user['full_name'] ?? ''));
                                    if ($label === '') {
                                        $label = (string) ($user['username'] ?? 'User');
                                    }
                                    ?>
                                    <label
                                        class="permission-check-row"
                                        data-search="<?= h(strtolower($label . ' ' . ($user['username'] ?? '') . ' ' . $userRole)) ?>"
                                    >
                                        <input
                                            type="checkbox"
                                            name="user_ids[]"
                                            value="<?= $userId ?>"
                                            <?= in_array($userId, $selectedUserIds, true) ? 'checked' : '' ?>
                                        >
                                        <span>
                                            <?= h($label) ?>
                                            <small><?= h(($user['username'] ?? '') . ' · ' . ($userRole !== '' ? ($roleLabels[$userRole] ?? app_role_label($userRole)) : 'no role')) ?></small>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <small>Tick one or more users. A user's own permissions replace their role's for the ticked items.</small>
                        </div>

                        <div class="permission-target-card">
                            <div class="permission-target-head">
                                <strong>Roles</strong>
                                <span>
                                    <button type="button" class="permission-link-btn" data-check-all="roles">All</button>
                                    <button type="button" class="permission-link-btn" data-check-none="roles">None</button>
                                </span>
                            </div>
                            <div class="permission-check-list" data-group="roles">
                                <?php foreach ($roleLabels as $role => $roleLabel): ?>
                                    <label class="permission-check-row">
                                        <input
                                            type="checkbox"
                                            name="roles[]"
                                            value="<?= h($role) ?>"
                                            <?= in_array($role, $selectedRoles, true) ? 'checked' : '' ?>
                                        >
                                        <span>
                                            <?= h($roleLabel) ?>
                                            <small><?= h($role) ?><?= $role === 'admin' ? ' · always has full access' : '' ?><?= $role === 'member' ? ' · fixed member-portal access' : '' ?></small>
                                        </span>
                                        <?php if (isset($customRoles[$role])): ?>
                                            <span class="permission-row-actions">
                                                <button type="button" class="permission-icon-btn" data-edit-role="<?= h($role) ?>" data-name="<?= h($roleLabel) ?>" title="Rename role" aria-label="Rename <?= h($roleLabel) ?>"><i class="fas fa-pen"></i></button>
                                                <button type="button" class="permission-icon-btn is-danger" data-delete-role="<?= h($role) ?>" data-name="<?= h($roleLabel) ?>" data-users="<?= app_role_user_count($conn, $role) ?>" title="Delete role" aria-label="Delete <?= h($roleLabel) ?>"><i class="fas fa-trash"></i></button>
                                            </span>
                                        <?php endif; ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <small>A role permission applies to every user with that role.</small>
                        </div>
                    </div>

                    <div class="permission-target-actions">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-eye"></i> Load Assigned Permissions
                        </button>
                        <a href="<?= h(BASE_URL . 'users/permissions.php') ?>" class="btn btn-secondary">
                            <i class="fas fa-rotate-left"></i> Clear Selection
                        </a>
                    </div>
                </form>

                <div class="permission-manage-bar">
                    <span><i class="fas fa-sliders"></i> Manage roles and permissions</span>
                    <button type="button" class="btn btn-outline-primary" id="openAddRole"><i class="fas fa-user-tag"></i> Add Role</button>
                    <button type="button" class="btn btn-outline-primary" id="openAddPermission"><i class="fas fa-key"></i> Add Permission</button>
                </div>

                <?php if ($totalTargets > 0): ?>
                    <hr style="margin:24px 0;">

                    <form method="post" id="permissionsForm">
                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

                        <?php foreach ($selectedUserIds as $userId): ?>
                            <input type="hidden" name="user_ids[]" value="<?= $userId ?>">
                        <?php endforeach; ?>

                        <?php foreach ($selectedRoles as $role): ?>
                            <input type="hidden" name="roles[]" value="<?= h($role) ?>">
                        <?php endforeach; ?>

                        <div class="permission-summary">
                            <strong>Editing permissions for:</strong>
                            <?= count($selectedUserIds) ?> selected user(s) and
                            <?= count($selectedRoles) ?> selected role(s).
                            <br>
                            <small>
                                A checked permission is currently assigned to every selected target.
                                A partially assigned permission is marked below and becomes fully assigned when checked and saved.
                            </small>
                        </div>

                        <div class="page-toolbar permission-page-toolbar">
                            <div class="page-toolbar-search">
                                <i class="fas fa-search"></i>
                                <input
                                    type="search"
                                    id="permissionSearch"
                                    class="form-control"
                                    placeholder="Search permissions..."
                                    autocomplete="off"
                                >
                            </div>
                            <div class="page-toolbar-actions">
                                <button type="button" class="btn btn-outline-primary page-toolbar-refresh" id="refreshPermissionSearch">
                                    <i class="fas fa-rotate-right"></i> Refresh
                                </button>
                                <button type="button" class="btn btn-outline-primary" id="expandAllModules">
                                    <i class="fas fa-angles-down"></i> Expand All
                                </button>
                                <button type="button" class="btn btn-outline-primary" id="collapseAllModules">
                                    <i class="fas fa-angles-up"></i> Collapse All
                                </button>
                                <button type="button" class="btn btn-secondary" id="selectAllPermissions">
                                    <i class="fas fa-square-check"></i> Select All
                                </button>
                                <button type="button" class="btn btn-secondary" id="clearAllPermissions">
                                    <i class="fas fa-square"></i> Clear All
                                </button>
                            </div>
                        </div>

                        <?php if ($permissionsByModule === []): ?>
                            <div class="alert alert-warning">No permissions are available in the permissions table.</div>
                        <?php else: ?>
                            <div class="permission-modules" id="permissionModules">
                                <?php foreach ($permissionsByModule as $moduleIndex => $modulePermissions): ?>
                                    <?php $module = (string) $moduleIndex; $moduleGridId = 'permModule' . substr(md5($module), 0, 10); ?>
                                    <section class="permission-module is-collapsed" data-module="<?= h(strtolower($module)) ?>">
                                        <div class="permission-module-heading">
                                            <button type="button" class="permission-module-expand" aria-expanded="false" aria-controls="<?= h($moduleGridId) ?>">
                                                <i class="fas fa-chevron-right permission-chevron" aria-hidden="true"></i>
                                                <h4><?= h($module) ?></h4>
                                                <span class="permission-module-count">0 / <?= count($modulePermissions) ?></span>
                                            </button>
                                            <label>
                                                <input type="checkbox" class="module-toggle">
                                                Select module
                                            </label>
                                        </div>

                                        <div class="permission-grid" id="<?= h($moduleGridId) ?>" hidden>
                                            <?php foreach ($modulePermissions as $permission): ?>
                                                <?php
                                                $permissionId = (int) $permission['id'];
                                                $assignedCount = (int) ($targetPermissionCounts[$permissionId] ?? 0);
                                                $checked = $totalTargets > 0 && $assignedCount === $totalTargets;
                                                $partial = $assignedCount > 0 && $assignedCount < $totalTargets;
                                                $searchText = strtolower(
                                                    $module . ' '
                                                    . ($permission['permission_name'] ?? '') . ' '
                                                    . ($permission['permission_key'] ?? '')
                                                );
                                                ?>
                                                <label
                                                    class="permission-item<?= $partial ? ' permission-partial' : '' ?>"
                                                    data-search="<?= h($searchText) ?>"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        class="permission-checkbox"
                                                        name="permissions[]"
                                                        value="<?= $permissionId ?>"
                                                        <?= $checked ? 'checked' : '' ?>
                                                        data-partial="<?= $partial ? '1' : '0' ?>"
                                                    >
                                                    <span>
                                                        <strong><?= h((string) $permission['permission_name']) ?></strong>
                                                        <small><?= h((string) $permission['permission_key']) ?></small>
                                                        <?php if ($partial): ?>
                                                            <em>
                                                                Assigned to <?= $assignedCount ?> of <?= $totalTargets ?> selected targets
                                                            </em>
                                                        <?php endif; ?>
                                                    </span>
                                                    <span class="permission-row-actions">
                                                        <button type="button" class="permission-icon-btn" data-edit-permission="<?= $permissionId ?>" data-name="<?= h((string) $permission['permission_name']) ?>" data-module="<?= h($module) ?>" data-key="<?= h((string) $permission['permission_key']) ?>" title="Edit permission" aria-label="Edit <?= h((string) $permission['permission_name']) ?>"><i class="fas fa-pen"></i></button>
                                                        <?php if ((int) ($permission['is_custom'] ?? 0) === 1): ?>
                                                            <button type="button" class="permission-icon-btn is-danger" data-delete-permission="<?= $permissionId ?>" data-name="<?= h((string) $permission['permission_name']) ?>" title="Delete permission" aria-label="Delete <?= h((string) $permission['permission_name']) ?>"><i class="fas fa-trash"></i></button>
                                                        <?php endif; ?>
                                                    </span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </section>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <div class="permission-save-bar">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save"></i> Save Permissions
                            </button>
                            <span id="selectedPermissionCount"></span>
                        </div>
                    </form>
                <?php else: ?>
                    <div class="alert alert-info" style="margin-top:22px;">
                        Select one or more users or roles, then click <strong>Load Assigned Permissions</strong>.
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="perm-modal-backdrop" id="permModalBackdrop" hidden></div>

<div class="perm-modal" id="roleModal" role="dialog" aria-modal="true" aria-labelledby="roleModalTitle" hidden>
    <form method="post" class="perm-dialog">
        <?= $keepFieldsHtml ?>
        <input type="hidden" name="form_action" id="roleFormAction" value="add_role">
        <input type="hidden" name="role_key" id="roleKeyField" value="">
        <div class="perm-modal-head">
            <h3 id="roleModalTitle"><i class="fas fa-user-tag"></i> Add Role</h3>
            <button type="button" class="perm-modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="perm-modal-body">
            <label for="roleNameField">Role name</label>
            <input type="text" id="roleNameField" name="role_name" class="form-control" maxlength="100" placeholder="e.g. Church Warden" required>
            <small id="roleModalHelp">After adding it, tick the role's permissions and save. Give users the role on the Users page.</small>
        </div>
        <div class="perm-modal-foot">
            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
            <button type="submit" class="btn btn-primary" id="roleSubmit"><i class="fas fa-plus"></i> Add Role</button>
        </div>
    </form>
</div>

<div class="perm-modal" id="permissionModal" role="dialog" aria-modal="true" aria-labelledby="permissionModalTitle" hidden>
    <form method="post" class="perm-dialog perm-dialog-lg">
        <?= $keepFieldsHtml ?>
        <input type="hidden" name="form_action" id="permissionFormAction" value="add_permission">
        <input type="hidden" name="permission_id" id="permissionIdField" value="">
        <div class="perm-modal-head">
            <h3 id="permissionModalTitle"><i class="fas fa-key"></i> Add Permission</h3>
            <button type="button" class="perm-modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="perm-modal-body">
            <div class="permission-add-fields">
                <div>
                    <label for="permNameField">Permission name</label>
                    <input type="text" id="permNameField" name="permission_name" class="form-control" maxlength="150" placeholder="e.g. View weekly warden report" required>
                </div>
                <div>
                    <label for="permModuleField">Module</label>
                    <input type="text" id="permModuleField" name="module_name" class="form-control" maxlength="100" list="permissionModuleList" placeholder="e.g. Reports" required>
                    <datalist id="permissionModuleList">
                        <?php foreach (array_keys($permissionsByModule) as $moduleName): ?>
                            <option value="<?= h((string) $moduleName) ?>">
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div>
                    <label for="permKeyField">Key <small id="permKeyHint">(optional)</small></label>
                    <input type="text" id="permKeyField" name="permission_key" class="form-control" maxlength="100" pattern="[a-z0-9_]+(\.[a-z0-9_]+)+" placeholder="made from module and name">
                </div>
            </div>
            <div id="permGrantBlock">
                <label>Give it to these roles now</label>
                <div class="permission-role-chips">
                    <?php foreach ($roleLabels as $role => $roleLabel): ?>
                        <?php if ($role === 'admin' || $role === 'member') continue; ?>
                        <label><input type="checkbox" name="grant_roles[]" value="<?= h($role) ?>"> <?= h($roleLabel) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <small id="permissionModalHelp"></small>
        </div>
        <div class="perm-modal-foot">
            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
            <button type="submit" class="btn btn-primary" id="permissionSubmit"><i class="fas fa-plus"></i> Add Permission</button>
        </div>
    </form>
</div>

<div class="perm-modal" id="deleteModal" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle" hidden>
    <form method="post" class="perm-dialog perm-dialog-sm">
        <?= $keepFieldsHtml ?>
        <input type="hidden" name="form_action" id="deleteFormAction" value="">
        <input type="hidden" name="role_key" id="deleteRoleKey" value="" disabled>
        <input type="hidden" name="permission_id" id="deletePermissionId" value="" disabled>
        <div class="perm-modal-head is-danger">
            <h3 id="deleteModalTitle"><i class="fas fa-triangle-exclamation"></i> Delete</h3>
            <button type="button" class="perm-modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="perm-modal-body">
            <p id="deleteModalText"></p>
            <small>This cannot be undone.</small>
        </div>
        <div class="perm-modal-foot">
            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
            <button type="submit" class="btn btn-danger" id="deleteSubmit"><i class="fas fa-trash"></i> Delete</button>
        </div>
    </form>
</div>

<div class="perm-modal" id="messageModal" role="dialog" aria-modal="true" aria-labelledby="messageModalTitle" hidden>
    <div class="perm-dialog perm-dialog-sm">
        <div class="perm-modal-head">
            <h3 id="messageModalTitle"><i class="fas fa-circle-info"></i> <span>Notice</span></h3>
            <button type="button" class="perm-modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="perm-modal-body"><p id="messageModalText"></p></div>
        <div class="perm-modal-foot">
            <button type="button" class="btn btn-secondary" data-close-modal id="messageCancel" hidden>Cancel</button>
            <button type="button" class="btn btn-primary" id="messageOk">OK</button>
        </div>
    </div>
</div>

<style>
.permission-target-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(260px, 1fr));
    gap: 20px;
}

.permission-multi-select {
    min-height: 230px;
    padding: 8px;
}

.permission-search {
    margin-bottom: 8px;
}

.permission-target-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:0 0 9px;color:#344054;font-size:13px}
.permission-link-btn{border:0;background:none;color:#4a1e8f;font-size:12px;font-weight:700;cursor:pointer;padding:2px 4px}
.permission-link-btn:hover{text-decoration:underline}
.permission-check-list{max-height:260px;overflow:auto;border:1px solid #d7dde6;border-radius:9px;background:#fff;padding:4px}
.permission-check-row[hidden]{display:none}
.permission-check-empty{padding:10px 8px;color:#667085;font-size:12px}
.permission-check-row{display:flex;align-items:flex-start;gap:9px;margin:0;padding:7px 8px;border-radius:7px;cursor:pointer;font-size:13px;color:#25324a}
.permission-check-row:hover{background:#f6f3fc}
.permission-check-row input{width:16px;height:16px;margin-top:2px;accent-color:#4a1e8f;flex:0 0 auto}
.permission-check-row small{display:block;color:#667085;font-size:11px}
.permission-check-row:has(input:checked){background:#f1ecfa}
.permission-add-grid{display:grid;grid-template-columns:minmax(240px,1fr) minmax(300px,2fr);gap:16px;margin-top:22px}
.permission-add-card{display:flex;flex-direction:column;gap:8px;padding:16px;background:#fbfcfe;border:1px solid #e6eaf0;border-radius:12px}
.permission-add-card h4{margin:0 0 4px;color:#25324a;font-size:14px;font-weight:750}
.permission-add-card label{margin:0;color:#344054;font-size:12px;font-weight:650}
.permission-add-card>small{color:#667085;font-size:11px}
.permission-add-card>.btn{align-self:flex-start;margin-top:4px}
.permission-add-fields{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.permission-role-chips{display:flex;flex-wrap:wrap;gap:6px}
.permission-chevron{width:12px;color:#4a1e8f;transition:transform .15s ease}
[aria-expanded="true"]>.permission-chevron{transform:rotate(90deg)}
.permission-module-expand{display:flex;align-items:center;gap:10px;flex:1;min-width:0;padding:0;border:0;background:none;font:inherit;text-align:left;cursor:pointer}
.permission-module-expand h4{margin:0}
.permission-module-count{margin-left:auto;padding:2px 9px;border-radius:999px;background:#eee8f8;color:#4a1e8f;font-size:11px;font-weight:750;white-space:nowrap}
.permission-module-count.has-some{background:#4a1e8f;color:#fff}
.permission-module.is-collapsed .permission-module-heading{border-bottom:0}
.permission-grid[hidden],.permission-add-grid[hidden]{display:none!important}
.permission-manage-bar{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-top:22px;padding:13px 16px;border:1px solid #e6eaf0;border-radius:12px;background:#fbfcfe}
.permission-manage-bar>span{margin-right:auto;color:#25324a;font-size:14px;font-weight:750}
.permission-row-actions{display:inline-flex;gap:4px;margin-left:auto;flex:0 0 auto;opacity:.55;transition:opacity .15s}
.permission-check-row:hover .permission-row-actions,.permission-item:hover .permission-row-actions,.permission-row-actions:focus-within{opacity:1}
.permission-icon-btn{display:inline-grid;place-items:center;width:26px;height:26px;padding:0;border:1px solid #dfe3e8;border-radius:7px;background:#fff;color:#4a1e8f;font-size:11px;cursor:pointer}
.permission-icon-btn:hover{border-color:#4a1e8f;background:#f6f3fc}
.permission-icon-btn.is-danger{color:#b42318}
.permission-icon-btn.is-danger:hover{border-color:#b42318;background:#fef3f2}
.perm-modal-backdrop{position:fixed;inset:0;z-index:1050;background:rgba(15,23,42,.55)}
.perm-modal{position:fixed;inset:0;z-index:1060;display:flex;align-items:flex-start;justify-content:center;overflow:auto;padding:60px 14px 30px}
.perm-modal[hidden],.perm-modal-backdrop[hidden]{display:none}
.perm-dialog{width:min(480px,100%);border-radius:16px;background:#fff;box-shadow:0 24px 60px rgba(15,23,42,.28);overflow:hidden;animation:permPop .16s ease-out}
.perm-dialog-lg{width:min(760px,100%)}
.perm-dialog-sm{width:min(420px,100%)}
@keyframes permPop{from{transform:translateY(10px) scale(.98);opacity:0}to{transform:none;opacity:1}}
.perm-modal-head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:16px 20px;border-bottom:1px solid #e8eaf0;background:linear-gradient(110deg,#fff 0%,#f7f5fc 100%)}
.perm-modal-head h3{margin:0;color:#172033;font-size:17px;font-weight:800}
.perm-modal-head h3 i{color:#4a1e8f;margin-right:6px}
.perm-modal-head.is-danger{background:#fef3f2}
.perm-modal-head.is-danger h3 i{color:#b42318}
.perm-modal-close{border:0;background:none;color:#64748b;font-size:26px;line-height:1;cursor:pointer}
.perm-modal-body{display:flex;flex-direction:column;gap:9px;padding:18px 20px}
.perm-modal-body label{margin:0;color:#344054;font-size:12px;font-weight:650}
.perm-modal-body small{color:#667085;font-size:11px}
.perm-modal-body p{margin:0;color:#25324a;line-height:1.55}
.perm-modal-foot{display:flex;justify-content:flex-end;gap:10px;padding:13px 20px;border-top:1px solid #e8eaf0;background:#f8fafc}
body.perm-modal-open{overflow:hidden}
.permission-role-chips label{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border:1px solid #dfe3e8;border-radius:999px;background:#fff;font-weight:600;cursor:pointer}
.permission-role-chips input{accent-color:#4a1e8f}
@media(max-width:800px){.permission-add-grid,.permission-add-fields{grid-template-columns:1fr}}

.permission-target-actions,
.permission-save-bar {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 16px;
}

.permission-summary {
    padding: 14px 16px;
    border: 1px solid #cfe2ff;
    border-radius: 8px;
    background: #eef6ff;
}

.permission-page-toolbar {
    margin: 18px 0;
}

.permission-modules {
    display: grid;
    gap: 18px;
}

.permission-module {
    border: 1px solid #e1e5ea;
    border-radius: 10px;
    overflow: hidden;
    background: #fff;
}

.permission-module-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    padding: 12px 15px;
    background: #f6f8fa;
    border-bottom: 1px solid #e1e5ea;
}

.permission-module-heading h4 {
    margin: 0;
}

.permission-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(255px, 1fr));
    gap: 10px;
    padding: 14px;
}

.permission-item {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    margin: 0;
    padding: 12px;
    border: 1px solid #dfe3e8;
    border-radius: 8px;
    cursor: pointer;
    transition: border-color .15s ease, background .15s ease;
}

.permission-item:hover {
    border-color: #0d6efd;
    background: #f8fbff;
}

.permission-item input {
    margin-top: 4px;
}

.permission-item span,
.permission-item small,
.permission-item em {
    display: block;
}

.permission-item small {
    margin-top: 3px;
    color: #6c757d;
}

.permission-item em {
    margin-top: 5px;
    color: #9a6700;
    font-size: 12px;
    font-style: normal;
}

.permission-partial {
    border-style: dashed;
    border-color: #d39e00;
    background: #fffbea;
}

.permission-save-bar {
    position: sticky;
    bottom: 0;
    z-index: 5;
    justify-content: space-between;
    margin-top: 22px;
    padding: 14px;
    border: 1px solid #dfe3e8;
    border-radius: 9px;
    background: rgba(255, 255, 255, .96);
    box-shadow: 0 -3px 12px rgba(0, 0, 0, .06);
}

@media (max-width: 800px) {
    .permission-target-grid {
        grid-template-columns: 1fr;
    }

    .permission-module-heading {
        align-items: flex-start;
        flex-direction: column;
    }
}

.permissions-page{max-width:1500px;margin:0 auto;padding:22px 24px 34px}
.permissions-page>.card{border:1px solid #e5eaf1;border-radius:16px;box-shadow:0 8px 26px rgba(15,23,42,.06);overflow:hidden}
.permissions-page>.card>.card-body{padding:24px}
.permission-page-header{display:flex;align-items:center;justify-content:flex-start;gap:14px;padding:20px 24px;background:linear-gradient(110deg,#fff 0%,#f7f5fc 100%);border-bottom:1px solid #e8eaf0}
.permission-heading-icon{display:grid;place-items:center;flex:0 0 48px;width:48px;height:48px;border-radius:14px;background:#eee8f8;color:#4a1e8f;font-size:20px}
.permission-heading-copy{min-width:0;flex:1}
.permission-heading-copy h3{margin:0 0 4px;color:#172033;font-size:20px;font-weight:800}
.permission-heading-copy small{color:#64748b;font-size:13px}
.permission-header-badge{display:inline-flex;align-items:center;gap:7px;padding:8px 11px;border-radius:999px;background:#f0fdf4;color:#166534;font-size:11px;font-weight:750;white-space:nowrap}
.permission-target-grid{gap:16px}
.permission-target-card{padding:16px;background:#fbfcfe;border:1px solid #e6eaf0;border-radius:12px}
.permission-target-card>label{display:block;margin:0 0 9px;color:#344054;font-size:13px}
.permission-target-card>small{display:block;margin-top:8px;color:#667085;font-size:11px;line-height:1.5}
.permission-target-card .form-control{border-color:#d7dde6;border-radius:9px}
.permission-target-card .permission-multi-select{min-height:220px;background:#fff}
.permission-target-actions{margin-top:14px}
.permission-summary{padding:16px 18px;border:1px solid #d9d2ec;border-left:4px solid #4a1e8f;border-radius:11px;background:#faf8ff;color:#344054;line-height:1.55}
.permission-summary small{display:inline-block;margin-top:5px;color:#667085}
.permission-modules{grid-template-columns:repeat(auto-fit,minmax(min(100%,440px),1fr));gap:14px}
.permission-module{border:1px solid #e3e8ef;border-radius:12px;box-shadow:0 2px 8px rgba(15,23,42,.035)}
.permission-module-heading{padding:13px 15px;background:#f8fafc}
.permission-module-heading h4{color:#25324a;font-size:14px;font-weight:750}
.permission-module-heading label{display:flex;align-items:center;gap:7px;margin:0;color:#475467;font-size:11px;font-weight:650}
.permission-grid{grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px;padding:12px}
.permission-item{min-height:68px;gap:10px;padding:10px;border-radius:9px;border-color:#e6eaf0;background:#fff}
.permission-item input{width:16px;height:16px;accent-color:#4a1e8f;flex:0 0 auto}
.permission-item strong{color:#25324a;font-size:12px;line-height:1.35}
.permission-item small{font-size:10px;overflow-wrap:anywhere}
.permission-partial{background:#fffcf0;border-color:#eadba7}
.permission-save-bar{margin-top:18px;padding:13px 16px;border:1px solid #e1e5ed;border-radius:12px;background:rgba(255,255,255,.97);box-shadow:0 -4px 18px rgba(15,23,42,.06)}
.permission-save-bar #selectedPermissionCount{color:#64748b;font-size:12px;font-weight:650}
@media(max-width:700px){.permissions-page{padding:14px 10px 24px}.permissions-page>.card>.card-body{padding:14px}.permission-page-header{padding:16px;align-items:flex-start}.permission-header-badge{display:none}.permission-modules{grid-template-columns:1fr}.permission-grid{grid-template-columns:1fr 1fr}}
@media(max-width:420px){.permission-grid{grid-template-columns:1fr}.permission-target-actions>.btn{width:100%}.permission-save-bar{align-items:stretch;flex-direction:column}.permission-save-bar>.btn{width:100%}}
</style>

<script>
(function () {
    'use strict';

    /* ---------- Popups ---------- */
    const backdrop = document.getElementById('permModalBackdrop');
    let openModalEl = null;
    let lastFocus = null;

    function openModal(id) {
        const modal = document.getElementById(id);
        if (!modal) return;
        if (openModalEl) closeModal();
        lastFocus = document.activeElement;
        backdrop.hidden = false;
        modal.hidden = false;
        openModalEl = modal;
        document.body.classList.add('perm-modal-open');
        const first = modal.querySelector('input:not([type=hidden]):not([disabled]), button.btn-primary, button.btn-danger');
        if (first) setTimeout(function () { first.focus(); }, 30);
    }
    function closeModal() {
        if (!openModalEl) return;
        openModalEl.hidden = true;
        backdrop.hidden = true;
        openModalEl = null;
        document.body.classList.remove('perm-modal-open');
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }
    backdrop.addEventListener('click', closeModal);
    document.querySelectorAll('[data-close-modal]').forEach(function (btn) { btn.addEventListener('click', closeModal); });
    document.addEventListener('keydown', function (event) { if (event.key === 'Escape') closeModal(); });

    // Message / confirm popup used instead of the browser's alert and confirm boxes.
    let messageOk = null;
    window.permMessage = function (text, options) {
        options = options || {};
        document.querySelector('#messageModalTitle span').textContent = options.title || 'Notice';
        document.getElementById('messageModalText').textContent = text;
        document.getElementById('messageOk').textContent = options.okText || 'OK';
        document.getElementById('messageCancel').hidden = !options.cancel;
        messageOk = options.onOk || null;
        openModal('messageModal');
    };
    document.getElementById('messageOk').addEventListener('click', function () {
        const action = messageOk;
        messageOk = null;
        closeModal();
        if (action) action();
    });

    function stop(event) { event.preventDefault(); event.stopPropagation(); }

    // Add / rename role.
    function roleModal(mode, key, name) {
        const editing = mode === 'edit';
        document.getElementById('roleFormAction').value = editing ? 'edit_role' : 'add_role';
        document.getElementById('roleKeyField').value = editing ? key : '';
        document.getElementById('roleNameField').value = editing ? name : '';
        document.getElementById('roleModalTitle').innerHTML = editing ? '<i class="fas fa-pen"></i> Rename Role' : '<i class="fas fa-user-tag"></i> Add Role';
        document.getElementById('roleSubmit').innerHTML = editing ? '<i class="fas fa-save"></i> Save Changes' : '<i class="fas fa-plus"></i> Add Role';
        document.getElementById('roleModalHelp').textContent = editing
            ? 'Only the name shown changes; users keep the role.'
            : "After adding it, tick the role's permissions and save. Give users the role on the Users page.";
        openModal('roleModal');
    }
    document.getElementById('openAddRole')?.addEventListener('click', function () { roleModal('add'); });
    document.querySelectorAll('[data-edit-role]').forEach(function (btn) {
        btn.addEventListener('click', function (event) { stop(event); roleModal('edit', btn.dataset.editRole, btn.dataset.name || ''); });
    });

    // Add / edit permission.
    function permissionModal(mode, data) {
        const editing = mode === 'edit';
        data = data || {};
        document.getElementById('permissionFormAction').value = editing ? 'edit_permission' : 'add_permission';
        document.getElementById('permissionIdField').value = editing ? data.id : '';
        document.getElementById('permNameField').value = editing ? data.name : '';
        document.getElementById('permModuleField').value = editing ? data.module : '';
        const key = document.getElementById('permKeyField');
        key.value = editing ? data.key : '';
        key.readOnly = editing;
        document.getElementById('permKeyHint').textContent = editing ? '(cannot be changed)' : '(optional)';
        document.getElementById('permGrantBlock').hidden = editing;
        document.querySelectorAll('#permGrantBlock input').forEach(function (box) { box.checked = false; box.disabled = editing; });
        document.getElementById('permissionModalTitle').innerHTML = editing ? '<i class="fas fa-pen"></i> Edit Permission' : '<i class="fas fa-key"></i> Add Permission';
        document.getElementById('permissionSubmit').innerHTML = editing ? '<i class="fas fa-save"></i> Save Changes' : '<i class="fas fa-plus"></i> Add Permission';
        document.getElementById('permissionModalHelp').textContent = editing
            ? 'Changing the module moves the permission to that group. Who has it does not change.'
            : 'A new permission only controls something once the website checks its key.';
        openModal('permissionModal');
    }
    document.getElementById('openAddPermission')?.addEventListener('click', function () { permissionModal('add'); });
    document.querySelectorAll('[data-edit-permission]').forEach(function (btn) {
        btn.addEventListener('click', function (event) {
            stop(event);
            permissionModal('edit', { id: btn.dataset.editPermission, name: btn.dataset.name || '', module: btn.dataset.module || '', key: btn.dataset.key || '' });
        });
    });

    // Delete role / permission.
    function deleteModal(kind, id, name, note) {
        document.getElementById('deleteFormAction').value = kind === 'role' ? 'delete_role' : 'delete_permission';
        const roleField = document.getElementById('deleteRoleKey');
        const permField = document.getElementById('deletePermissionId');
        roleField.disabled = kind !== 'role';
        permField.disabled = kind === 'role';
        roleField.value = kind === 'role' ? id : '';
        permField.value = kind === 'role' ? '' : id;
        document.getElementById('deleteModalTitle').innerHTML = '<i class="fas fa-triangle-exclamation"></i> Delete ' + (kind === 'role' ? 'Role' : 'Permission');
        const text = document.getElementById('deleteModalText');
        text.textContent = '';
        text.append('Delete ' + (kind === 'role' ? 'the role ' : 'the permission '));
        const strong = document.createElement('strong');
        strong.textContent = name;
        text.append(strong, '? ' + note);
        openModal('deleteModal');
    }
    document.querySelectorAll('[data-delete-role]').forEach(function (btn) {
        btn.addEventListener('click', function (event) {
            stop(event);
            const users = Number(btn.dataset.users || 0);
            if (users > 0) {
                window.permMessage(users + ' user(s) still have the role "' + (btn.dataset.name || '') + '". Give them another role on the Users page before deleting it.', { title: 'Role in use' });
                return;
            }
            deleteModal('role', btn.dataset.deleteRole, btn.dataset.name || '', 'Its permissions are removed too.');
        });
    });
    document.querySelectorAll('[data-delete-permission]').forEach(function (btn) {
        btn.addEventListener('click', function (event) {
            stop(event);
            deleteModal('permission', btn.dataset.deletePermission, btn.dataset.name || '', 'It is taken away from every role and user that has it.');
        });
    });

    const userSearch = document.getElementById('userSearch');
    const userChecks = document.getElementById('userChecks');

    if (userSearch && userChecks) {
        userSearch.addEventListener('input', function () {
            const needle = this.value.trim().toLowerCase();

            // Every word typed must appear in the user's name, username or role.
            const words = needle.split(/\s+/).filter(Boolean);
            let shown = 0;
            userChecks.querySelectorAll('.permission-check-row').forEach(function (row) {
                const hay = row.dataset.search || '';
                const matches = words.every(function (word) { return hay.includes(word); });
                row.hidden = !matches;
                if (matches) shown++;
            });

            let empty = userChecks.querySelector('.permission-check-empty');
            if (!empty) {
                empty = document.createElement('div');
                empty.className = 'permission-check-empty';
                userChecks.appendChild(empty);
            }
            empty.textContent = 'No users match "' + this.value.trim() + '".';
            empty.hidden = shown > 0;
        });
        // Enter in the search box would submit the form and clear the search.
        userSearch.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') event.preventDefault();
        });
    }

    function setGroup(group, checked) {
        const list = document.querySelector('.permission-check-list[data-group="' + group + '"]');
        if (!list) return;
        list.querySelectorAll('.permission-check-row').forEach(function (row) {
            if (row.hidden) return;
            const box = row.querySelector('input[type="checkbox"]');
            if (box) box.checked = checked;
        });
    }
    document.querySelectorAll('[data-check-all]').forEach(function (btn) {
        btn.addEventListener('click', function () { setGroup(btn.dataset.checkAll, true); });
    });
    document.querySelectorAll('[data-check-none]').forEach(function (btn) {
        btn.addEventListener('click', function () { setGroup(btn.dataset.checkNone, false); });
    });

    const permissionForm = document.getElementById('permissionsForm');
    if (!permissionForm) {
        return;
    }

    const permissionCheckboxes = Array.from(
        permissionForm.querySelectorAll('.permission-checkbox')
    );
    const selectedCount = document.getElementById('selectedPermissionCount');
    const permissionSearch = document.getElementById('permissionSearch');

    // Visually mark permissions assigned to only some selected targets.
    permissionCheckboxes.forEach(function (checkbox) {
        if (checkbox.dataset.partial === '1' && !checkbox.checked) {
            checkbox.indeterminate = true;
        }

        checkbox.addEventListener('change', function () {
            this.indeterminate = false;
            this.dataset.partial = '0';
            const item = this.closest('.permission-item');
            if (item) {
                item.classList.remove('permission-partial');
            }
            updateCountAndModules();
        });
    });

    function visiblePermissionCheckboxes() {
        return permissionCheckboxes.filter(function (checkbox) {
            const item = checkbox.closest('.permission-item');
            return item && item.style.display !== 'none';
        });
    }

    function updateCountAndModules() {
        const count = permissionCheckboxes.filter(function (checkbox) {
            return checkbox.checked;
        }).length;

        if (selectedCount) {
            selectedCount.textContent = count + ' permission(s) selected';
        }

        permissionForm.querySelectorAll('.permission-module').forEach(function (module) {
            const moduleCheckboxes = Array.from(module.querySelectorAll('.permission-checkbox'));
            const moduleToggle = module.querySelector('.module-toggle');
            const checkedCount = moduleCheckboxes.filter(function (checkbox) {
                return checkbox.checked;
            }).length;

            if (moduleToggle) {
                moduleToggle.checked = moduleCheckboxes.length > 0 && checkedCount === moduleCheckboxes.length;
                moduleToggle.indeterminate = checkedCount > 0 && checkedCount < moduleCheckboxes.length;
            }

            const countBadge = module.querySelector('.permission-module-count');
            if (countBadge) {
                countBadge.textContent = checkedCount + ' / ' + moduleCheckboxes.length;
                countBadge.classList.toggle('has-some', checkedCount > 0);
            }
        });
    }

    // Modules start collapsed; open one by clicking its heading.
    function setModuleOpen(module, open) {
        const button = module.querySelector('.permission-module-expand');
        const grid = module.querySelector('.permission-grid');
        if (!button || !grid) return;
        grid.hidden = !open;
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
        module.classList.toggle('is-collapsed', !open);
    }
    const allModules = Array.from(permissionForm.querySelectorAll('.permission-module'));
    allModules.forEach(function (module) {
        const button = module.querySelector('.permission-module-expand');
        if (button) {
            button.addEventListener('click', function () {
                setModuleOpen(module, button.getAttribute('aria-expanded') !== 'true');
            });
        }
    });
    document.getElementById('expandAllModules')?.addEventListener('click', function () {
        allModules.forEach(function (module) { if (module.style.display !== 'none') setModuleOpen(module, true); });
    });
    document.getElementById('collapseAllModules')?.addEventListener('click', function () {
        allModules.forEach(function (module) { setModuleOpen(module, false); });
    });

    const selectAllButton = document.getElementById('selectAllPermissions');
    if (selectAllButton) {
        selectAllButton.addEventListener('click', function () {
            visiblePermissionCheckboxes().forEach(function (checkbox) {
                checkbox.checked = true;
                checkbox.indeterminate = false;
                checkbox.dataset.partial = '0';
                const item = checkbox.closest('.permission-item');
                if (item) item.classList.remove('permission-partial');
            });
            updateCountAndModules();
        });
    }

    const clearAllButton = document.getElementById('clearAllPermissions');
    if (clearAllButton) {
        clearAllButton.addEventListener('click', function () {
            visiblePermissionCheckboxes().forEach(function (checkbox) {
                checkbox.checked = false;
                checkbox.indeterminate = false;
                checkbox.dataset.partial = '0';
                const item = checkbox.closest('.permission-item');
                if (item) item.classList.remove('permission-partial');
            });
            updateCountAndModules();
        });
    }

    permissionForm.querySelectorAll('.module-toggle').forEach(function (toggle) {
        toggle.addEventListener('change', function () {
            const module = this.closest('.permission-module');
            if (!module) return;

            module.querySelectorAll('.permission-checkbox').forEach(function (checkbox) {
                const item = checkbox.closest('.permission-item');
                if (item && item.style.display === 'none') return;

                checkbox.checked = toggle.checked;
                checkbox.indeterminate = false;
                checkbox.dataset.partial = '0';
                if (item) item.classList.remove('permission-partial');
            });

            updateCountAndModules();
        });
    });

    if (permissionSearch) {
        permissionSearch.addEventListener('input', function () {
            const needle = this.value.trim().toLowerCase();

            permissionForm.querySelectorAll('.permission-module').forEach(function (module) {
                let visibleItems = 0;

                module.querySelectorAll('.permission-item').forEach(function (item) {
                    const matches = needle === '' || (item.dataset.search || '').includes(needle);
                    item.style.display = matches ? '' : 'none';
                    if (matches) visibleItems++;
                });

                module.style.display = visibleItems > 0 ? '' : 'none';
                // While searching, show the matches; clearing the search folds everything again.
                setModuleOpen(module, needle !== '' && visibleItems > 0);
            });
        });

        document.getElementById('refreshPermissionSearch')?.addEventListener('click', function () {
            permissionSearch.value = '';
            permissionSearch.dispatchEvent(new Event('input'));
        });
    }

    let saveConfirmed = false;
    permissionForm.addEventListener('submit', function (event) {
        if (saveConfirmed) return;
        event.preventDefault();
        const targetCount = <?= (int) $totalTargets ?>;
        if (targetCount < 1) {
            window.permMessage('Select at least one user or role.');
            return;
        }
        window.permMessage(
            'Save the ticked permissions for the selected users and roles? Their existing permissions on this page will be replaced.',
            { title: 'Save permissions', okText: 'Save Permissions', cancel: true, onOk: function () {
                saveConfirmed = true;
                permissionForm.requestSubmit ? permissionForm.requestSubmit() : permissionForm.submit();
            } }
        );
    });

    updateCountAndModules();
}());
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
