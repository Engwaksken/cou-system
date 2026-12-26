<?php
declare(strict_types=1);

/** Who added, changed or removed church money records, and who opened or downloaded financial reports. */
require_once '../config/config.php';
requireLogin(); // Top leaders only: see enforce_finance_access().
$pageTitle = 'Finance Activity Log';
activity_log_ensure_table($conn);

$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$date = static fn(string $key, string $default): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET[$key] ?? '')) ? (string)$_GET[$key] : $default;
$from = $date('from', date('Y-m-d', strtotime('-30 days')));
$to = $date('to', date('Y-m-d'));
if ($from > $to) [$from, $to] = [$to, $from];
$kinds = ['added' => ['Added', 'success'], 'changed' => ['Changed', 'warning'], 'removed' => ['Removed', 'danger'], 'opened' => ['Opened', 'info'], 'downloaded' => ['Downloaded', 'secondary']];
$kind = isset($kinds[$_GET['kind'] ?? '']) ? (string)$_GET['kind'] : '';
$search = trim((string)($_GET['search'] ?? ''));
$perPage = 50;
$page = max(1, (int)($_GET['page'] ?? 1));

$where = "FROM activity_logs l LEFT JOIN users u ON u.id=l.user_id
    WHERE l.action LIKE ? AND l.created_at>=? AND l.created_at<? + INTERVAL 1 DAY AND (l.description LIKE ? OR COALESCE(u.full_name,'') LIKE ?)";
$params = [$kind !== '' ? 'finance\_' . $kind : 'finance\_%', $from, $to, "%$search%", "%$search%"];
$count = $conn->prepare("SELECT COUNT(*) $where");
$count->bind_param('sssss', ...$params);
$count->execute();
$total = (int)$count->get_result()->fetch_row()[0];
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$list = $conn->prepare("SELECT l.*, COALESCE(NULLIF(u.full_name,''), u.username, 'Unknown') AS person $where ORDER BY l.id DESC LIMIT $perPage OFFSET " . ($page - 1) * $perPage);
$list->bind_param('sssss', ...$params);
$list->execute();
$rows = $list->get_result()->fetch_all(MYSQLI_ASSOC);

// Members' names, for the entries that belong to one.
$memberIds = [];
foreach ($rows as &$row) {
    $row['info'] = json_decode((string)$row['details'], true) ?: [];
    if ($id = (int)($row['info']['entry']['member_id'] ?? 0)) $memberIds[$id] = $id;
}
unset($row);
$names = $memberIds ? array_column($conn->query('SELECT id, full_name FROM members WHERE id IN (' . implode(',', $memberIds) . ')')->fetch_all(MYSQLI_ASSOC), 'full_name', 'id') : [];
$label = static fn(string $field): string => ucfirst(str_replace('_', ' ', $field));
$link = static fn(int $n): string => '?' . http_build_query(['from' => $from, 'to' => $to, 'kind' => $kind, 'search' => $search, 'page' => $n]);

require_once __DIR__ . '/report-filter.php';
include '../includes/header.php';
include '../includes/sidebar.php';
?>
<div class="main-content"><?php include '../includes/topbar.php'; ?><div class="content-area">
<div class="page-header"><div><h2><i class="fas fa-clock-rotate-left"></i> Finance Activity Log</h2><p class="text-muted mb-0">Who recorded, changed or removed church money, and who opened the financial reports. Removed entries are kept here in full.</p></div></div>
<div class="filter-bar mb-3">
    <form method="get" class="report-filter" autocomplete="off">
        <input type="search" name="search" class="form-control report-filter-search" value="<?= $e($search) ?>" placeholder="Person, receipt number or record" aria-label="Search">
        <select name="kind" class="form-control" aria-label="Kind of activity"><option value="">All activity</option><?php foreach ($kinds as $key => [$name]): ?><option value="<?= $key ?>"<?= $key === $kind ? ' selected' : '' ?>><?= $name ?></option><?php endforeach; ?></select>
        <input type="date" name="from" class="form-control" value="<?= $e($from) ?>" aria-label="From">
        <input type="date" name="to" class="form-control" value="<?= $e($to) ?>" aria-label="To">
        <noscript><button class="btn btn-primary btn-sm">Show</button></noscript>
    </form>
</div>
<?php report_filter_assets(); ?>
<div class="card"><div class="card-body">
    <div class="table-responsive"><table class="table">
        <thead><tr><th>When</th><th>Who</th><th>What</th><th>Details</th></tr></thead><tbody>
        <?php foreach ($rows as $row): [$name, $tone] = $kinds[substr($row['action'], 8)] ?? [$row['action'], 'secondary']; $info = $row['info']; ?>
        <tr>
            <td><?= $e(date('j M Y, g:i a', strtotime($row['created_at']))) ?></td>
            <td><?= $e($row['person']) ?></td>
            <td><span class="badge badge-<?= $tone ?>"><?= $e($name) ?></span> <?= $e($row['description']) ?></td>
            <td><?php if (!empty($info['changes'])): ?>
                <?php foreach ($info['changes'] as $field => [$old, $new]): ?><div><b><?= $e($label((string)$field)) ?>:</b> <?= $e($old ?? '' ?: 'empty') ?> &rarr; <?= $e($new ?? '' ?: 'empty') ?></div><?php endforeach; ?>
            <?php elseif (!empty($info['entry'])): ?>
                <details><summary><?= $e($names[(int)($info['entry']['member_id'] ?? 0)] ?? 'Show the entry') ?></summary><?php foreach ($info['entry'] as $field => $value): if ((string)$value === '') continue; ?><div><b><?= $e($label((string)$field)) ?>:</b> <?= $e($value) ?></div><?php endforeach; ?></details>
            <?php elseif (!empty($info['filters'])): foreach ($info['filters'] as $field => $value): if (is_array($value) || (string)$value === '') continue; ?><div><b><?= $e($label((string)$field)) ?>:</b> <?= $e($value) ?></div><?php endforeach; endif; ?></td>
        </tr>
        <?php endforeach; if (!$rows): ?><tr><td colspan="4" class="text-muted">Nothing was recorded for these dates.</td></tr><?php endif; ?>
        </tbody></table></div>
    <?php if ($pages > 1): ?><div class="d-flex justify-content-between align-items-center"><?php if ($page > 1): ?><a class="btn btn-outline" href="<?= $e($link($page - 1)) ?>">Newer</a><?php else: ?><span></span><?php endif; ?><span>Page <?= $page ?> of <?= $pages ?></span><?php if ($page < $pages): ?><a class="btn btn-outline" href="<?= $e($link($page + 1)) ?>">Older</a><?php else: ?><span></span><?php endif; ?></div><?php endif; ?>
</div></div>
</div></div>
<?php include '../includes/footer.php'; ?>
