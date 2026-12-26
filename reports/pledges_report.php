<?php
require_once '../config/config.php';
requireLogin();

function e($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function money($v): string {
    return number_format((float)$v);
}

function fmtDate($date): string {
    if (empty($date) || strtotime($date) === false) return '-';
    return date('d M Y', strtotime($date));
}

$from = $_GET['from'] ?? date('Y-01-01');
$to   = $_GET['to'] ?? date('Y-m-d');

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-01-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to = date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];

// Overdue is not a saved status: it is a pledge past its due date that is not fully paid.
$statuses = [
    'Pending'   => "p.status='Pending'",
    'Partial'   => "p.status='Partial'",
    'Fulfilled' => "p.status='Fulfilled'",
    'Overdue'   => "p.status IN ('Pending','Partial') AND p.due_date < CURDATE()",
    'Cancelled' => "p.status='Cancelled'",
];
$status = is_string($_GET['status'] ?? null) && isset($statuses[$_GET['status']]) ? $_GET['status'] : '';
$where = 'p.pledge_date BETWEEN ? AND ?' . ($status !== '' ? " AND {$statuses[$status]}" : '');

$generated = date('d F Y, H:i');

/* ========================
   FETCH PLEDGES
======================== */
$stmt = $conn->prepare("
    SELECT 
        p.*,
        m.full_name AS full_name,
        m.member_no,
        pr.name AS project_name
    FROM pledges p
    LEFT JOIN members m ON m.id = p.member_id
    LEFT JOIN projects pr ON pr.id = p.project_id
    WHERE $where
    ORDER BY COALESCE(TRIM(p.pledge_no),'')='', TRIM(p.pledge_no) NOT REGEXP '^[0-9]+$', CAST(p.pledge_no AS UNSIGNED), p.pledge_no, p.pledge_date, p.id
");
$stmt->bind_param("ss", $from, $to);
$stmt->execute();
$rows = $stmt->get_result();

/* ========================
   SUMMARY STATS
======================== */
// Cancelled pledges are not owed, so they only count when the Cancelled status is chosen.
$statsWhere = $where . ($status === '' ? " AND COALESCE(p.status,'')<>'Cancelled'" : '');
$statsStmt = $conn->prepare("
    SELECT 
        COALESCE(SUM(p.amount_pledged),0) AS total_pledged,
        COALESCE(SUM(p.amount_paid),0) AS total_paid
    FROM pledges p
    WHERE $statsWhere
");
$statsStmt->bind_param("ss", $from, $to);
$statsStmt->execute();
$stats = $statsStmt->get_result()->fetch_assoc();
$statsStmt->close();

// How many pledges of each status there are between the dates.
$countSql = [];
foreach ($statuses as $name => $condition) $countSql[] = "COALESCE(SUM($condition),0) AS `$name`";
$countStmt = $conn->prepare('SELECT ' . implode(', ', $countSql) . ' FROM pledges p WHERE p.pledge_date BETWEEN ? AND ?');
$countStmt->bind_param('ss', $from, $to);
$countStmt->execute();
$counts = $countStmt->get_result()->fetch_assoc();
$countStmt->close();

$outstanding = $stats['total_pledged'] - $stats['total_paid'];

/* ========================
   HTML REPORT
======================== */
ob_start();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
body{font-family:DejaVu Sans,Arial,sans-serif;font-size:10px;padding:20px}
.hdr{border-bottom:3px solid #20c997;margin-bottom:15px}
.hdr h2{color:#20c997}
.meta{float:right;font-size:9px}
table{width:100%;border-collapse:collapse;margin-bottom:12px}
th{background:#4a1e8f;color:#fff;padding:5px}
td{padding:4px;border-bottom:1px solid #eee}
.r{text-align:right}
.sec td{background:#d0f5ed;font-weight:bold}
.tot td{background:#20c997;color:#fff;font-weight:bold}
.pending td{background:#fff9c4}
.overdue td{background:#ffd7d7}
.fulfilled td{background:#d4edda}
.cancelled td{background:#eee;color:#666}
</style>
</head>
<body>

<div class="hdr">
  <div class="meta">
    <?= fmtDate($from) ?> - <?= fmtDate($to) ?><br>
    <?= e($generated) ?>
  </div>
  <h2><?= $status !== '' ? e(strtoupper($status)) . ' ' : '' ?>PLEDGES REPORT</h2>
</div>

<table>
<tr><td>Total Pledged</td><td class="r"><?= money($stats['total_pledged']) ?></td></tr>
<tr><td>Paid</td><td class="r"><?= money($stats['total_paid']) ?></td></tr>
<tr><td><strong>Outstanding</strong></td><td class="r"><?= money($outstanding) ?></td></tr>

<?php if ($status !== ''): ?>
<tr class="sec">
<td><?= e($status) ?> pledges</td>
<td class="r"><?= (int)$rows->num_rows ?></td>
</tr>
<?php else: ?>
<tr class="sec">
<td>Pending: <?= (int)$counts['Pending'] ?></td>
<td>Partial: <?= (int)$counts['Partial'] ?></td>
</tr>

<tr class="sec">
<td>Fulfilled: <?= (int)$counts['Fulfilled'] ?></td>
<td>Overdue: <?= (int)$counts['Overdue'] ?></td>
</tr>
<?php if ((int)$counts['Cancelled'] > 0): ?>
<tr class="sec">
<td colspan="2">Cancelled: <?= (int)$counts['Cancelled'] ?> (not included in the totals)</td>
</tr>
<?php endif; ?>
<?php endif; ?>
</table>

<table>
<thead>
<tr>
<th>No</th><th>Member</th><th>Project</th>
<th class="r">Pledged</th>
<th class="r">Paid</th>
<th class="r">Balance</th>
<th>Status</th>
</tr>
</thead>
<tbody>

<?php while($r = $rows->fetch_assoc()):
    $bal = $r['amount_pledged'] - $r['amount_paid'];
    $overdue = (in_array($r['status'], ['Pending', 'Partial'], true) && $r['due_date'] && $r['due_date'] < date('Y-m-d'));

    $cls = $r['status'] == 'Cancelled' ? 'cancelled' : ($r['status'] == 'Fulfilled' ? 'fulfilled' : ($overdue ? 'overdue' : 'pending'));
?>
<tr class="<?= $cls ?>">
<td><?= e($r['pledge_no']) ?></td>
<td><?= e($r['full_name'] ?? '-') ?></td>
<td><?= e($r['project_name'] ?? 'General') ?></td>
<td class="r"><?= money($r['amount_pledged']) ?></td>
<td class="r"><?= money($r['amount_paid']) ?></td>
<td class="r"><?= money($bal) ?></td>
<td>
    <?= e($r['status']) ?>
    <?= $overdue ? '️ OVERDUE' : '' ?>
</td>
</tr>
<?php endwhile; ?>
<?php if ($rows->num_rows === 0): ?><tr><td colspan="7">No pledges match these choices.</td></tr><?php endif; ?>

</tbody>

<tfoot>
<tr class="tot">
<td colspan="3">TOTAL</td>
<td class="r"><?= money($stats['total_pledged']) ?></td>
<td class="r"><?= money($stats['total_paid']) ?></td>
<td class="r"><?= money($outstanding) ?></td>
<td></td>
</tr>
</tfoot>
</table>

</body>
</html>
<?php
require_once __DIR__ . '/report-branding.php';
$html = report_brand_html(ob_get_clean());

/* ========================
   PDF EXPORT
======================== */
if (isset($_GET['pdf'])) {

    $autoload = __DIR__ . '/../vendor/autoload.php';

    if (!file_exists($autoload)) {
        die('Run: composer require dompdf/dompdf');
    }

    require_once $autoload;

    $options = new \Dompdf\Options();
    $options->set('isHtml5ParserEnabled', true);

    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->render();

    $dompdf->stream(($status !== '' ? $status . '_' : '') . "Pledges_Report_" . date('Ymd') . ".pdf");
    exit;
}

/* ========================
   UI PREVIEW
======================== */
require_once __DIR__ . '/report-filter.php';
include '../includes/header.php';
include '../includes/sidebar.php';
?>

<div class="main-content">
<?php include '../includes/topbar.php'; ?>

<div class="content-area">

<div class="page-header">
<h2>Pledges Report</h2>

<div>
<a href="index.php" class="btn btn-secondary mr-1"><i class="fas fa-arrow-left"></i> Back to Reports</a>
<a href="?from=<?= e($from) ?>&to=<?= e($to) ?><?= $status !== '' ? '&status=' . e($status) : '' ?>&pdf=1" class="btn btn-danger">
PDF
</a>
</div>
</div>

<div class="filter-bar mb-3">
    <form method="get" class="report-filter" autocomplete="off">
        <label class="rf-wide" for="rfStatus">Status</label>
        <select id="rfStatus" name="status" class="form-control" aria-label="Status">
            <option value="">All statuses</option>
            <?php foreach ($statuses as $name => $condition): ?><option value="<?= e($name) ?>"<?= $name === $status ? ' selected' : '' ?>><?= e($name) ?> (<?= (int)$counts[$name] ?>)</option><?php endforeach; ?>
        </select>
        <label class="rf-wide" for="rfFrom">From</label>
        <input type="date" id="rfFrom" name="from" value="<?= e($from) ?>" class="form-control" aria-label="From">
        <label class="rf-wide" for="rfTo">To</label>
        <input type="date" id="rfTo" name="to" value="<?= e($to) ?>" class="form-control" aria-label="To">
        <noscript><button class="btn btn-primary btn-sm">Show</button></noscript>
        <strong class="report-filter-label" role="status"></strong>
    </form>
</div>
<?php report_filter_assets(); ?>

<div class="card">
<div class="card-body p-0">
<iframe srcdoc="<?= e($html) ?>" style="width:100%;height:700px;border:none"></iframe>
</div>
</div>

</div>
</div>

<?php include '../includes/footer.php'; ?>
