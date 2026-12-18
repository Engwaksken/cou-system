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

$selectedUserIds = permissionIntIds((array) ($_GET['user_ids'] ?? []));
$selectedRoles   = permissionRoles((array) ($_GET['roles'] ?? []), $knownRoles);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrfToken, $postedToken)) {
        setFlash('The form session expired. Refresh the page and try again.', 'danger');
        permissionRedirect([], []);
    }

    $formAction = (string) ($_POST['form_action'] ?? 'save');

    if ($formAction === 'add_role') {
        try {
            $newRole = app_role_create($conn, (string) ($_POST['role_name'] ?? ''), (int) ($_SESSION['user_id'] ?? 0));
            setFlash('Role "' . h(app_roles($conn)[$newRole] ?? $newRole) . '" added. Tick its permissions below and save.', 'success');
            permissionRedirect([], [$newRole]);
        } catch (Throwable $exception) {
            setFlash('The role was not added: ' . h($exception->getMessage()), 'danger');
            permissionRedirect([], []);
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
            permissionRedirect([], []);
        }
        if (!preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $permKey) || strlen($permKey) > 100) {
            setFlash('The permission key must look like module.action, using small letters, numbers and underscores.', 'danger');
            permissionRedirect([], []);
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
            $insert = $conn->prepare('INSERT INTO permissions (permission_key, permission_name, module_name) VALUES (?, ?, ?)');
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
            permissionRedirect([], $grantRoles);
        } catch (Throwable $exception) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            setFlash('The permission was not added: ' . h($exception->getMessage()), 'danger');
            permissionRedirect([], []);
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
    'SELECT id, permission_key, permission_name, module_name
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

                <div class="permission-collapse-panel">
                <button type="button" class="permission-collapse-btn" aria-expanded="false" aria-controls="permissionAddPanel">
                    <i class="fas fa-chevron-right permission-chevron" aria-hidden="true"></i>
                    <span><i class="fas fa-plus-circle"></i> Add a role or permission</span>
                </button>
                <div class="permission-add-grid" id="permissionAddPanel" hidden>
                    <form method="post" class="permission-add-card">
                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="form_action" value="add_role">
                        <h4><i class="fas fa-user-tag"></i> Add a role</h4>
                        <label for="newRoleName">Role name</label>
                        <input type="text" id="newRoleName" name="role_name" class="form-control" maxlength="100" placeholder="e.g. Church Warden" required>
                        <small>After adding it, tick the role's permissions and save. Give users the role on the Users page.</small>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-plus"></i> Add Role</button>
                    </form>

                    <form method="post" class="permission-add-card">
                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="form_action" value="add_permission">
                        <h4><i class="fas fa-key"></i> Add a permission</h4>
                        <div class="permission-add-fields">
                            <div>
                                <label for="newPermName">Permission name</label>
                                <input type="text" id="newPermName" name="permission_name" class="form-control" maxlength="150" placeholder="e.g. View weekly warden report" required>
                            </div>
                            <div>
                                <label for="newPermModule">Module</label>
                                <input type="text" id="newPermModule" name="module_name" class="form-control" maxlength="100" list="permissionModuleList" placeholder="e.g. Reports" required>
                                <datalist id="permissionModuleList">
                                    <?php foreach (array_keys($permissionsByModule) as $moduleName): ?>
                                        <option value="<?= h($moduleName) ?>">
                                    <?php endforeach; ?>
                                </datalist>
                            </div>
                            <div>
                                <label for="newPermKey">Key <small>(optional)</small></label>
                                <input type="text" id="newPermKey" name="permission_key" class="form-control" maxlength="100" pattern="[a-z0-9_]+(\.[a-z0-9_]+)+" placeholder="made from module and name">
                            </div>
                        </div>
                        <label>Give it to these roles now</label>
                        <div class="permission-role-chips">
                            <?php foreach ($roleLabels as $role => $roleLabel): ?>
                                <?php if ($role === 'admin' || $role === 'member') continue; ?>
                                <label><input type="checkbox" name="grant_roles[]" value="<?= h($role) ?>"> <?= h($roleLabel) ?></label>
                            <?php endforeach; ?>
                        </div>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-plus"></i> Add Permission</button>
                    </form>
                </div>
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
.permission-collapse-panel{margin-top:22px;border:1px solid #e6eaf0;border-radius:12px;background:#fbfcfe}
.permission-collapse-btn{display:flex;align-items:center;gap:10px;width:100%;padding:13px 16px;border:0;background:none;color:#25324a;font:inherit;font-size:14px;font-weight:750;text-align:left;cursor:pointer}
.permission-collapse-panel .permission-add-grid{margin:0;padding:0 16px 16px}
.permission-chevron{width:12px;color:#4a1e8f;transition:transform .15s ease}
[aria-expanded="true"]>.permission-chevron{transform:rotate(90deg)}
.permission-module-expand{display:flex;align-items:center;gap:10px;flex:1;min-width:0;padding:0;border:0;background:none;font:inherit;text-align:left;cursor:pointer}
.permission-module-expand h4{margin:0}
.permission-module-count{margin-left:auto;padding:2px 9px;border-radius:999px;background:#eee8f8;color:#4a1e8f;font-size:11px;font-weight:750;white-space:nowrap}
.permission-module-count.has-some{background:#4a1e8f;color:#fff}
.permission-module.is-collapsed .permission-module-heading{border-bottom:0}
.permission-grid[hidden],.permission-add-grid[hidden]{display:none!important}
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

    const userSearch = document.getElementById('userSearch');
    const userChecks = document.getElementById('userChecks');

    if (userSearch && userChecks) {
        userSearch.addEventListener('input', function () {
            const needle = this.value.trim().toLowerCase();

            userChecks.querySelectorAll('.permission-check-row').forEach(function (row) {
                const matches = needle === '' || (row.dataset.search || '').includes(needle);
                row.hidden = !matches;
            });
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

    // "Add a role or permission" starts folded.
    document.querySelectorAll('.permission-collapse-btn').forEach(function (btn) {
        const panel = document.getElementById(btn.getAttribute('aria-controls'));
        if (!panel) return;
        btn.addEventListener('click', function () {
            const open = btn.getAttribute('aria-expanded') !== 'true';
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            panel.hidden = !open;
        });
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

    permissionForm.addEventListener('submit', function (event) {
        const targetCount = <?= (int) $totalTargets ?>;
        if (targetCount < 1) {
            event.preventDefault();
            alert('Select at least one user or role.');
            return;
        }

        const confirmed = window.confirm(
            'Save the selected permissions for all selected users and roles? Existing direct permissions for those targets will be replaced.'
        );

        if (!confirmed) {
            event.preventDefault();
        }
    });

    updateCountAndModules();
}());
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
