<?php
declare(strict_types=1);

/**
 * Permanently deletes a website user. Only administrators may call it (see is_super_admin()).
 *
 * The member record linked to the user, with its pledges and giving, is always kept. A user who recorded
 * church money is refused, so the accounts keep showing who recorded each entry; deactivate them instead.
 */
require_once __DIR__ . '/finance-log.php';

/** What belongs only to the account itself and goes with it: table => column holding the user's id. */
const USER_OWN_TABLES = [
    'user_permissions'           => 'user_id',
    'member_push_devices'        => 'user_id',
    'member_api_tokens'          => 'user_id',
    'member_api_password_resets' => 'user_id',
    'member_api_login_codes'     => 'user_id',
];

/** Runs a statement with the user's id as its only value; returns the first number of a SELECT, else the rows changed. */
function user_delete_run(mysqli $conn, string $sql, int $id): int
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new RuntimeException($conn->error);
    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) throw new RuntimeException($stmt->error);
    $result = $stmt->get_result();
    $value = $result ? (int)($result->fetch_row()[0] ?? 0) : $stmt->affected_rows;
    $stmt->close();
    return $value;
}

/** Tables that would lose records or the name of who recorded money, as [table, column] pairs. */
function user_delete_protected(mysqli $conn): array
{
    $pairs = [];
    $columns = $conn->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND DATA_TYPE IN ('int','bigint') AND COLUMN_NAME LIKE '%\\_by'");
    while ($columns && $row = $columns->fetch_row()) {
        $table = strtolower((string)$row[0]);
        if (isset(FINANCE_RECORDS[$table]) || str_starts_with($table, 'procurement_')) $pairs[$table . '.' . $row[1]] = [$table, (string)$row[1]];
    }
    // Records the database itself would remove together with the user.
    $links = $conn->query("SELECT k.TABLE_NAME, k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
        WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME='users' AND r.DELETE_RULE<>'SET NULL'");
    while ($links && $row = $links->fetch_row()) {
        $table = strtolower((string)$row[0]);
        if ($table !== 'members' && !isset(USER_OWN_TABLES[$table])) $pairs[$table . '.' . $row[1]] = [$table, (string)$row[1]];
    }
    return array_values($pairs);
}

/** Deletes the user and returns their name. Throws InvalidArgumentException with the reason when they must be kept. */
function user_delete(mysqli $conn, int $id, int $currentUserId): string
{
    if (!is_super_admin()) throw new InvalidArgumentException('Only an administrator can delete users.');
    if ($id <= 0) throw new InvalidArgumentException('Invalid user ID.');
    if ($id === $currentUserId) throw new InvalidArgumentException('You cannot delete your own account.');

    $result = $conn->query("SELECT id, username, full_name, role, email, phone, status, created_at FROM users WHERE id=$id");
    $user = $result ? $result->fetch_assoc() : null;
    if (!$user) throw new InvalidArgumentException('This user has already been deleted.');
    $name = (string)($user['full_name'] ?: $user['username']);

    foreach (user_delete_protected($conn) as [$table, $column]) {
        if (user_delete_run($conn, "SELECT COUNT(*) FROM `$table` WHERE `$column`=?", $id) > 0) {
            throw new InvalidArgumentException($name . ' has recorded or approved church money or other records that must be kept. Deactivate the account instead: they can no longer sign in, and the records still show who made them.');
        }
    }

    activity_log_ensure_table($conn);
    $conn->begin_transaction();
    try {
        // First, because the database removes a member together with the user they are linked to.
        $user['member_ids'] = [];
        $members = $conn->query("SELECT id FROM members WHERE user_id=$id");
        while ($members && $row = $members->fetch_row()) $user['member_ids'][] = (int)$row[0];
        user_delete_run($conn, 'UPDATE members SET user_id=NULL WHERE user_id=?', $id);
        if (user_delete_run($conn, 'SELECT COUNT(*) FROM members WHERE user_id=?', $id) > 0) throw new RuntimeException('The member record could not be kept.');

        foreach (USER_OWN_TABLES as $table => $column) {
            $found = access_table_exists($conn, $table) ? $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'") : false;
            if ($found && $found->num_rows > 0) user_delete_run($conn, "DELETE FROM `$table` WHERE `$column`=?", $id);
        }
        if (!activity_log($conn, $currentUserId, 'user_deleted', 'Deleted system user: ' . $name, ['user' => $user], $id)) {
            throw new RuntimeException('The deletion could not be written to the activity log.');
        }
        user_delete_run($conn, 'DELETE FROM users WHERE id=?', $id);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return $name;
}
