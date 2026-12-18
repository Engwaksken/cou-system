<?php
declare(strict_types=1);

/*
 * Church Support Fund: 10% of each Sunday's collection, offertory, tithe, thanksgiving and pledge payments.
 * Only the treasurer (and administrators) can generate it.
 */
require_once '../config/config.php';
requireLogin();
require_once __DIR__ . '/sunday-income.php';

$role = strtolower(trim((string)($_SESSION['role'] ?? '')));
if (!in_array($role, ['treasurer', 'admin'], true)) {
    http_response_code(403);
    echo '<!doctype html><html><head><meta charset="utf-8"><title>Access denied</title></head><body style="font-family:Arial;padding:40px"><h2>Access denied</h2><p>Only the treasurer can generate the Church Support Fund report.</p><p><a href="' . htmlspecialchars(BASE_URL . 'dashboard.php') . '">Return to dashboard</a></p></body></html>';
    exit;
}

function sf_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function sf_money($v): string { return number_format((float)$v); }

$from = si_valid_date((string)($_GET['from'] ?? ''), date('Y-m-01'));
$to   = si_valid_date((string)($_GET['to'] ?? ''), date('Y-m-t'));
if ($from > $to) [$from, $to] = [$to, $from];

$rate = CHURCH_SUPPORT_FUND_RATE;
$ratePct = rtrim(rtrim(number_format($rate * 100, 2), '0'), '.');
$sources = sunday_income_sources();
$rows = sunday_income_rows($conn, $from, $to, true);
$totals = array_fill_keys(array_keys($sources), 0.0) + ['total' => 0.0];
foreach ($rows as $r) {
    foreach ($totals as $k => $_) $totals[$k] += $r[$k];
}
$fundTotal = $totals['total'] * $rate;

require_once __DIR__ . '/../includes/user-names.php';
$treasurer = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''));
$treasurer = user_real_name($conn, $treasurer, (int)($_SESSION['user_id'] ?? 0)) ?? $treasurer;
$generated = date('d F Y, H:i');
$period = date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to));

ob_start();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Church Support Fund (<?= sf_e($ratePct) ?>%)</title>
<style>
body{font-family:DejaVu Sans,Arial,sans-serif;font-size:10px;color:#1f2937;padding:18px}
h3{margin:0 0 4px;color:#4a1e8f}
.meta{color:#555;margin:0 0 12px}
table{width:100%;border-collapse:collapse;margin-bottom:14px}
th{background:#4a1e8f;color:#fff;padding:6px 5px;text-align:left;font-size:9.5px}
td{padding:5px;border-bottom:1px solid #e5e7eb}
.r{text-align:right}
.fund{background:#fef3c7;font-weight:bold}
.tot td{background:#166534;color:#fff;font-weight:bold}
.tot td.fund{background:#b45309;color:#fff}
.muted{color:#9ca3af}
.summary td{padding:7px;border:1px solid #e5e7eb}
.summary .big{font-size:15px;font-weight:bold;color:#b45309}
.sign{margin-top:36px;width:100%}
.sign td{width:33%;text-align:center;padding-top:30px;border:0}
.sign span{display:block;border-top:1px solid #6b7280;margin:0 14px;padding-top:4px}
</style>
</head>
<body>
<h3>Church Support Fund — <?= sf_e($ratePct) ?>% of Sunday Income</h3>
<p class="meta">Period: <?= sf_e($period) ?> &nbsp;|&nbsp; Generated <?= sf_e($generated) ?><?= $treasurer !== '' ? ' by ' . sf_e($treasurer) : '' ?></p>

<table>
<tr>
  <th>Week ending Sunday</th>
  <?php foreach ($sources as $label): ?><th class="r"><?= sf_e($label) ?></th><?php endforeach; ?>
  <th class="r">Total</th>
  <th class="r">Support Fund (<?= sf_e($ratePct) ?>%)</th>
</tr>
<?php if (!$rows): ?>
<tr><td colspan="<?= count($sources) + 3 ?>" class="muted">There are no Sundays in this period.</td></tr>
<?php endif; ?>
<?php foreach ($rows as $r): ?>
<tr>
  <td><?= sf_e(date('D d M Y', strtotime($r['date']))) ?></td>
  <?php foreach ($sources as $key => $_): ?><td class="r<?= $r[$key] == 0 ? ' muted' : '' ?>"><?= sf_money($r[$key]) ?></td><?php endforeach; ?>
  <td class="r"><strong><?= sf_money($r['total']) ?></strong></td>
  <td class="r fund"><?= sf_money($r['total'] * $rate) ?></td>
</tr>
<?php endforeach; ?>
<tr class="tot">
  <td>TOTAL (<?= count($rows) ?> Sunday<?= count($rows) === 1 ? '' : 's' ?>)</td>
  <?php foreach ($sources as $key => $_): ?><td class="r"><?= sf_money($totals[$key]) ?></td><?php endforeach; ?>
  <td class="r"><?= sf_money($totals['total']) ?></td>
  <td class="r fund"><?= sf_money($fundTotal) ?></td>
</tr>
</table>

<table class="summary">
<tr><td>Total Sunday income</td><td class="r">UGX <?= sf_money($totals['total']) ?></td></tr>
<tr><td>Church Support Fund due (<?= sf_e($ratePct) ?>%)</td><td class="r big">UGX <?= sf_money($fundTotal) ?></td></tr>
<tr><td>Balance retained (<?= sf_e(100 - (float)$ratePct) ?>%)</td><td class="r">UGX <?= sf_money($totals['total'] - $fundTotal) ?></td></tr>
</table>
<p class="muted">Each Sunday includes the whole week that ends on it (Monday to Sunday): offertory (loose collection and envelopes), tithe, thanksgiving and pledge payments. Weekday income counts towards the following Sunday, so income after the last Sunday of this period belongs to the next period.</p>

<table class="sign">
<tr>
  <td><span>Treasurer</span></td>
  <td><span>Vicar / Priest in Charge</span></td>
  <td><span>Date</span></td>
</tr>
</table>
</body>
</html>
<?php
require_once __DIR__ . '/report-branding.php';
$html = report_brand_html((string)ob_get_clean());

if (isset($_GET['pdf'])) {
    si_stream_pdf($html, 'Church_Support_Fund_' . str_replace('-', '', $from) . '_' . str_replace('-', '', $to) . '.pdf', 'landscape');
}

$pageTitle = 'Church Support Fund';
include '../includes/header.php';
include '../includes/sidebar.php';
$query = 'from=' . rawurlencode($from) . '&to=' . rawurlencode($to);
?>
<div class="main-content">
<?php include '../includes/topbar.php'; ?>
<div class="content-area">
  <div class="page-header">
    <h2><i class="fas fa-hand-holding-heart"></i> Church Support Fund (<?= sf_e($ratePct) ?>%)</h2>
    <div>
      <a href="index.php" class="btn btn-secondary mr-1"><i class="fas fa-arrow-left"></i> Reports</a>
      <a href="?<?= sf_e($query) ?>&pdf=1" class="btn btn-danger"><i class="fas fa-file-pdf"></i> Download PDF</a>
    </div>
  </div>

  <div class="filter-bar mb-3">
    <form method="get" class="form-inline flex-wrap" style="gap:8px">
      <label class="font-weight-bold" for="sfFrom">From</label>
      <input type="date" id="sfFrom" name="from" value="<?= sf_e($from) ?>" class="form-control form-control-sm">
      <label class="font-weight-bold" for="sfTo">To</label>
      <input type="date" id="sfTo" name="to" value="<?= sf_e($to) ?>" class="form-control form-control-sm">
      <button class="btn btn-primary btn-sm"><i class="fas fa-search"></i> Generate</button>
      <strong class="text-primary">Due: UGX <?= sf_money($fundTotal) ?></strong>
    </form>
  </div>

  <div class="card">
    <div class="card-body p-0">
      <iframe srcdoc="<?= sf_e($html) ?>" style="width:100%;height:720px;border:none" title="Church Support Fund report"></iframe>
    </div>
  </div>
</div>
</div>
<?php include '../includes/footer.php'; ?>
