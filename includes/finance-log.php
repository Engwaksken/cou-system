<?php
declare(strict_types=1);

/**
 * The record of everything done with church money: who added, changed or removed an entry, and who opened or
 * downloaded a financial report. Kept in activity_logs with actions that start with "finance_"; church leaders
 * read it on Reports > Finance Activity Log. A removed entry is copied here in full first, so it is never lost.
 */
require_once __DIR__ . '/activity-logger.php';

/** Tables with money records and what to call an entry of each. */
const FINANCE_RECORDS = [
    'offertory'               => 'Offertory',
    'tithe'                   => 'Tithe',
    'thanksgiving'            => 'Thanksgiving',
    'good_samaritan'          => 'Good Samaritan collection',
    'contributions'           => 'Project contribution',
    'fundraising'             => 'Fundraising campaign',
    'fundraising_collections' => 'Fundraising collection',
    'pledges'                 => 'Pledge',
    'pledge_payments'         => 'Pledge payment',
    'expenses'                => 'Expense',
    'mission_finance'         => 'Mission money entry',
    'mothers_union'           => 'Mothers\' Union subscription',
    'mothers_union_payments'  => 'Mothers\' Union payment',
    'fathers_union'           => 'Fathers\' Union subscription',
    'church_harvests'         => 'Harvest',
];

/** The entry as it is now; null when there is none. Read it before changing the entry. */
function finance_row(mysqli $conn, string $table, int $id): ?array
{
    if ($id <= 0 || !isset(FINANCE_RECORDS[$table])) return null;
    $result = $conn->query("SELECT * FROM `$table` WHERE id=$id LIMIT 1");
    return $result ? ($result->fetch_assoc() ?: null) : null;
}

function finance_log_write(mysqli $conn, string $verb, string $table, int $id, array $row, array $details, ?int $userId): bool
{
    $amount = $row['amount'] ?? $row['total_amount'] ?? $row['amount_pledged'] ?? $row['subscription'] ?? $row['amount_collected'] ?? $row['target_amount'] ?? null;
    $number = trim((string)($row['receipt_no'] ?? $row['pledge_no'] ?? $row['campaign_no'] ?? $row['mu_no'] ?? $row['fu_no'] ?? $row['reference_no'] ?? ''));
    $text = FINANCE_RECORDS[$table] . ' ' . ($number !== '' ? $number : "#$id") . ' ' . $verb . ($amount !== null ? ' (UGX ' . number_format((float)$amount) . ')' : '');
    return activity_log($conn, $userId ?? ((int)($_SESSION['user_id'] ?? 0) ?: null), 'finance_' . $verb, $text, ['table' => $table, 'id' => $id] + $details);
}

/**
 * Call after saving an entry, with what finance_row() gave before (null for a new entry).
 * A problem with the log never stops an entry that is already saved; it goes to the error log.
 */
function finance_log_saved(mysqli $conn, string $table, int $id, ?array $before = null, ?int $userId = null): void
{
    try {
        $row = finance_row($conn, $table, $id);
        if (!$row) return;
        if ($before === null) {
            finance_log_write($conn, 'added', $table, $id, $row, ['entry' => $row], $userId);
            return;
        }
        $changes = [];
        foreach ($row as $field => $value) {
            if ($field !== 'updated_at' && (string)$value !== (string)($before[$field] ?? '')) $changes[$field] = [$before[$field] ?? null, $value];
        }
        if ($changes) finance_log_write($conn, 'changed', $table, $id, $row, ['changes' => $changes], $userId);
    } catch (Throwable $e) {
        error_log('[finance-log] ' . $e->getMessage());
    }
}

/** Call before removing an entry. Keeps a full copy, and stops the removal when the copy cannot be kept. */
function finance_log_removed(mysqli $conn, string $table, int $id, ?int $userId = null): void
{
    $row = finance_row($conn, $table, $id);
    if ($row && !finance_log_write($conn, 'removed', $table, $id, $row, ['entry' => $row], $userId)) {
        throw new RuntimeException('This entry was not removed, because a copy of it could not be kept.');
    }
}

/** A report or list of finances was opened or downloaded. The same one again within ten minutes is not repeated. */
function finance_log_viewed(mysqli $conn, string $page): void
{
    $query = $_GET;
    ksort($query);
    $key = md5($page . json_encode($query));
    if (($_SESSION['finance_viewed'][$key] ?? 0) > time() - 600) return;
    $_SESSION['finance_viewed'] = array_filter($_SESSION['finance_viewed'] ?? [], static fn($t) => $t > time() - 600) + [$key => time()];
    $download = isset($_GET['pdf']) || str_contains((string)($_GET['action'] ?? ''), 'export') || str_starts_with(basename($page), 'download');
    $name = ucwords(trim(str_replace(['/', '_', '-', '.php', 'index'], [' ', ' ', ' ', '', ''], $page)));
    activity_log($conn, (int)($_SESSION['user_id'] ?? 0) ?: null, $download ? 'finance_downloaded' : 'finance_opened', $name . ($download ? ' downloaded' : ' opened'), ['page' => $page] + ($query ? ['filters' => $query] : []));
}
