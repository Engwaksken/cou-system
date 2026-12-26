<?php
declare(strict_types=1);

/*
 * Weekly report for the church warden: one week (Monday to Sunday) of offertory per service with the
 * names of who counted and who witnessed it, the other income, the expenses, and the balance.
 * Staff who are not top leaders get the latest Sunday's collections only: no other day, expenses or balance.
 */
require_once '../config/config.php';
requireLogin();
require_permission('reports.view');
require_once __DIR__ . '/sunday-income.php';
require_once __DIR__ . '/../includes/user-names.php';
require_once __DIR__ . '/../includes/service-options.php';

function ww_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function ww_money($v): string { return number_format((float)$v); }

/** Rows of a prepared query with two date parameters, or [] when the table is missing or the query fails. */
function ww_rows(mysqli $conn, string $table, string $sql, string $from, string $to): array
{
    if (!si_table_exists($conn, $table)) return [];
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return [];
        $stmt->bind_param('ss', $from, $to);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        return [];
    }
}
function ww_sum(mysqli $conn, string $table, string $amount, string $date, string $from, string $to): float
{
    $rows = ww_rows($conn, $table, "SELECT COALESCE(SUM(`$amount`),0) t FROM `$table` WHERE DATE(`$date`) BETWEEN ? AND ?", $from, $to);
    return (float)($rows[0]['t'] ?? 0);
}

// The week: Monday to Sunday around the chosen day (default: the week that ends this coming Sunday).
$day = new DateTimeImmutable(si_valid_date((string)($_GET['week_of'] ?? ''), date('Y-m-d')));
$monday = $day->modify('-' . (((int)$day->format('N')) - 1) . ' days');
$sunday = $monday->modify('+6 days');
$from = $monday->format('Y-m-d');
$to = $sunday->format('Y-m-d');
$sundayOnly = finance_scope_date();
if ($sundayOnly !== null) $from = $to = $sundayOnly;
$reportTitle = $sundayOnly !== null ? "Warden's Sunday Report" : "Warden's Weekly Report";

// Offertory per service, with names instead of pledge numbers for counted / witnessed by.
$offertory = ww_rows($conn, 'offertory', 'SELECT * FROM offertory WHERE service_date BETWEEN ? AND ? ORDER BY service_date, id', $from, $to);
$offertory = array_map(fn(array $r): array => offertory_with_names($conn, $r), $offertory);
$offTotals = ['envelope_total' => 0.0, 'loose_total' => 0.0, 'total_amount' => 0.0];
$counters = []; $witnesses = [];
foreach ($offertory as $r) {
    foreach ($offTotals as $k => $_) $offTotals[$k] += (float)($r[$k] ?? 0);
    foreach (preg_split('/\s*[,;\/&]\s*|\s+and\s+/i', (string)($r['counted_by'] ?? '')) ?: [] as $n) if (trim($n) !== '') $counters[trim($n)] = true;
    foreach (preg_split('/\s*[,;\/&]\s*|\s+and\s+/i', (string)($r['witnessed_by'] ?? '')) ?: [] as $n) if (trim($n) !== '') $witnesses[trim($n)] = true;
}

$income = [
    'Offertory (envelope + loose)' => $offTotals['total_amount'],
    'Tithe'                        => ww_sum($conn, 'tithe', 'amount', 'tithe_date', $from, $to),
    'Thanksgiving'                 => ww_sum($conn, 'thanksgiving', 'amount', 'thanksgiving_date', $from, $to),
    'Pledge payments'              => ww_sum($conn, 'pledge_payments', 'amount', 'paid_on', $from, $to),
    'Contributions'                => ww_sum($conn, 'contributions', 'amount', 'contributed_on', $from, $to),
    'Good Samaritan'               => ww_sum($conn, 'good_samaritan', 'amount', 'given_on', $from, $to),
];
$incomeTotal = array_sum($income);

$expenses = $sundayOnly !== null ? [] : ww_rows($conn, 'expenses', 'SELECT expense_date, category, description, paid_to, amount FROM expenses WHERE expense_date BETWEEN ? AND ? ORDER BY expense_date, id', $from, $to);
$expenseTotal = array_sum(array_map(fn($r) => (float)$r['amount'], $expenses));

$sundayRows = $sundayOnly !== null ? [] : sunday_income_rows($conn, $from, $to, true);
$sundayTotal = array_sum(array_column($sundayRows, 'total'));

$preparer = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''));
$preparer = user_real_name($conn, $preparer, (int)($_SESSION['user_id'] ?? 0)) ?? $preparer;
$generated = date('d F Y, H:i');
$weekLabel = $monday->format('D d M') . ' – ' . $sunday->format('D d M Y');
if ($sundayOnly !== null) $weekLabel = date('l d F Y', strtotime($sundayOnly));

ob_start();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title><?= ww_e($reportTitle) ?></title>
<style>
body{font-family:DejaVu Sans,Arial,sans-serif;font-size:10px;color:#1f2937;padding:18px}
h3{margin:0 0 4px;color:#4a1e8f}
h4{margin:16px 0 6px;color:#4a1e8f;font-size:12px;border-bottom:1px solid #e5e7eb;padding-bottom:3px}
.meta{color:#555;margin:0 0 10px}
table{width:100%;border-collapse:collapse;margin-bottom:8px}
th{background:#4a1e8f;color:#fff;padding:5px;text-align:left;font-size:9.5px}
td{padding:5px;border-bottom:1px solid #e5e7eb;vertical-align:top}
.r{text-align:right}
.tot td{background:#166534;color:#fff;font-weight:bold}
.neg td{background:#991b1b;color:#fff;font-weight:bold}
.muted{color:#9ca3af}
.names td{border:1px solid #e5e7eb;padding:7px;width:50%}
.names b{display:block;color:#4a1e8f;margin-bottom:3px}
.sign{margin-top:34px;width:100%}
.sign td{width:25%;text-align:center;padding-top:30px;border:0}
.sign span{display:block;border-top:1px solid #6b7280;margin:0 10px;padding-top:4px}
</style>
</head>
<body>
<h3><?= ww_e($reportTitle) ?></h3>
<p class="meta"><?= $sundayOnly !== null ? '' : 'Week: ' ?><?= ww_e($weekLabel) ?> &nbsp;|&nbsp; Generated <?= ww_e($generated) ?><?= $preparer !== '' ? ' by ' . ww_e($preparer) : '' ?></p>

<h4>1. Offertory by service — counted and witnessed</h4>
<table>
<tr><th>Date</th><th>Service</th><th class="r">Envelope</th><th class="r">Loose</th><th class="r">Total</th><th>Counted By</th><th>Witnessed By</th></tr>
<?php if (!$offertory): ?><tr><td colspan="7" class="muted">No offertory was recorded <?= $sundayOnly !== null ? 'on this Sunday' : 'this week' ?>.</td></tr><?php endif; ?>
<?php foreach ($offertory as $r): ?>
<tr>
  <td><?= ww_e(date('D d M', strtotime((string)$r['service_date']))) ?></td>
  <td><?= ww_e(service_label((string)($r['service_type'] ?? ''), (string)($r['service_session'] ?? ''))) ?></td>
  <td class="r"><?= ww_money($r['envelope_total'] ?? 0) ?></td>
  <td class="r"><?= ww_money($r['loose_total'] ?? 0) ?></td>
  <td class="r"><strong><?= ww_money($r['total_amount'] ?? 0) ?></strong></td>
  <td><?= ww_e(trim((string)($r['counted_by'] ?? '')) ?: '—') ?></td>
  <td><?= ww_e(trim((string)($r['witnessed_by'] ?? '')) ?: '—') ?></td>
</tr>
<?php endforeach; ?>
<tr class="tot"><td colspan="2">TOTAL OFFERTORY</td><td class="r"><?= ww_money($offTotals['envelope_total']) ?></td><td class="r"><?= ww_money($offTotals['loose_total']) ?></td><td class="r"><?= ww_money($offTotals['total_amount']) ?></td><td colspan="2"></td></tr>
</table>

<table class="names">
<tr>
  <td><b>Counted by</b><?= $counters ? ww_e(implode(', ', array_keys($counters))) : '<span class="muted">Not recorded</span>' ?></td>
  <td><b>Witnessed by</b><?= $witnesses ? ww_e(implode(', ', array_keys($witnesses))) : '<span class="muted">Not recorded</span>' ?></td>
</tr>
</table>

<h4>2. <?= $sundayOnly !== null ? 'Collections on this Sunday' : 'Income for the week' ?></h4>
<table>
<tr><th>Source</th><th class="r">Amount (UGX)</th></tr>
<?php foreach ($income as $label => $amount): ?>
<tr><td><?= ww_e($label) ?></td><td class="r<?= $amount == 0 ? ' muted' : '' ?>"><?= ww_money($amount) ?></td></tr>
<?php endforeach; ?>
<tr class="tot"><td>TOTAL INCOME</td><td class="r"><?= ww_money($incomeTotal) ?></td></tr>
</table>

<?php if ($sundayOnly === null): ?>
<h4>3. Sunday income (whole week, Monday to Sunday)</h4>
<table>
<tr><th>Sunday</th><?php foreach (sunday_income_sources() as $label): ?><th class="r"><?= ww_e($label) ?></th><?php endforeach; ?><th class="r">Total</th></tr>
<?php foreach ($sundayRows as $r): ?>
<tr><td><?= ww_e(date('D d M Y', strtotime($r['date']))) ?></td><?php foreach (sunday_income_sources() as $key => $_): ?><td class="r"><?= ww_money($r[$key]) ?></td><?php endforeach; ?><td class="r"><strong><?= ww_money($r['total']) ?></strong></td></tr>
<?php endforeach; ?>
<?php if (count($sundayRows) !== 1): ?><tr class="tot"><td colspan="<?= count(sunday_income_sources()) + 1 ?>">TOTAL</td><td class="r"><?= ww_money($sundayTotal) ?></td></tr><?php endif; ?>
</table>

<h4>4. Expenses for the week</h4>
<table>
<tr><th>Date</th><th>Category</th><th>Description</th><th>Paid To</th><th class="r">Amount (UGX)</th></tr>
<?php if (!$expenses): ?><tr><td colspan="5" class="muted">No expenses were recorded this week.</td></tr><?php endif; ?>
<?php foreach ($expenses as $x): ?>
<tr><td><?= ww_e(date('D d M', strtotime((string)$x['expense_date']))) ?></td><td><?= ww_e($x['category']) ?></td><td><?= ww_e($x['description']) ?></td><td><?= ww_e($x['paid_to'] ?: '—') ?></td><td class="r"><?= ww_money($x['amount']) ?></td></tr>
<?php endforeach; ?>
<tr class="tot"><td colspan="4">TOTAL EXPENSES</td><td class="r"><?= ww_money($expenseTotal) ?></td></tr>
</table>

<h4>5. Summary</h4>
<table>
<tr><td>Total income</td><td class="r">UGX <?= ww_money($incomeTotal) ?></td></tr>
<tr><td>Total expenses</td><td class="r">UGX <?= ww_money($expenseTotal) ?></td></tr>
<tr class="<?= $incomeTotal - $expenseTotal < 0 ? 'neg' : 'tot' ?>"><td>Balance for the week</td><td class="r">UGX <?= ww_money($incomeTotal - $expenseTotal) ?></td></tr>
</table>

<?php endif; ?>
<table class="sign">
<tr>
  <td><span>People's Warden</span></td>
  <td><span>Vicar's Warden</span></td>
  <td><span>Treasurer</span></td>
  <td><span>Vicar / Priest in Charge</span></td>
</tr>
</table>
</body>
</html>
<?php
require_once __DIR__ . '/report-branding.php';
$html = report_brand_html((string)ob_get_clean());

if (isset($_GET['pdf'])) {
    si_stream_pdf($html, ($sundayOnly !== null ? 'Warden_Sunday_Report_' . date('Ymd', strtotime($sundayOnly)) : 'Warden_Weekly_Report_' . $monday->format('Ymd')) . '.pdf', 'landscape');
}

$pageTitle = $reportTitle;
require_once __DIR__ . '/report-filter.php';
include '../includes/header.php';
include '../includes/sidebar.php';
$prev = $monday->modify('-7 days')->format('Y-m-d');
$next = $monday->modify('+7 days')->format('Y-m-d');
?>
<div class="main-content">
<?php include '../includes/topbar.php'; ?>
<div class="content-area">
  <div class="page-header">
    <h2><i class="fas fa-clipboard-list"></i> <?= ww_e($reportTitle) ?></h2>
    <div>
      <a href="index.php" class="btn btn-secondary mr-1"><i class="fas fa-arrow-left"></i> Reports</a>
      <a href="?week_of=<?= ww_e($from) ?>&pdf=1" class="btn btn-danger"><i class="fas fa-file-pdf"></i> Download PDF</a>
    </div>
  </div>

  <?php if ($sundayOnly === null): ?><div class="filter-bar mb-3">
    <form method="get" class="report-filter" autocomplete="off">
      <a class="btn btn-outline-primary btn-sm" href="?week_of=<?= ww_e($prev) ?>" aria-label="Previous week"><i class="fas fa-chevron-left"></i> <span class="rf-wide">Previous week</span></a>
      <label class="rf-wide" for="wwDay">Any day in the week</label>
      <input type="date" id="wwDay" name="week_of" value="<?= ww_e($from) ?>" class="form-control">
      <noscript><button class="btn btn-primary btn-sm">Show</button></noscript>
      <a class="btn btn-outline-primary btn-sm" href="?week_of=<?= ww_e($next) ?>" aria-label="Next week"><span class="rf-wide">Next week</span> <i class="fas fa-chevron-right"></i></a>
      <strong class="report-filter-label" role="status"><?= ww_e($weekLabel) ?></strong>
    </form>
  </div>
  <?php report_filter_assets(); endif; ?>

  <div class="card">
    <div class="card-body p-0">
      <iframe srcdoc="<?= ww_e($html) ?>" style="width:100%;height:760px;border:none" title="Warden's weekly report"></iframe>
    </div>
  </div>
</div>
</div>
<?php include '../includes/footer.php'; ?>
