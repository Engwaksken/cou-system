<?php
/**
 * PDF receipt for a baptism fee payment.
 * Each baptism keeps one running payment total, so the receipt shows the
 * amount paid to date, the fee and any balance still owed.
 */
require_once '../config/config.php';
requireLogin();
require_permission('baptism.view');
require_once __DIR__ . '/../includes/receipt-branding.php';
require_once __DIR__ . '/../includes/baptism-payment.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    die('Database connection not found.');
}
$conn->set_charset('utf8mb4');

function bpr_h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function bpr_money($amount): string { return 'UGX ' . number_format((float)$amount, 0); }
function bpr_amount_words($number): string {
    $number = (int)round((float)$number);
    if (class_exists('NumberFormatter')) {
        $fmt = new NumberFormatter('en', NumberFormatter::SPELLOUT);
        return ucwords((string)$fmt->format($number)) . ' Uganda Shillings Only';
    }
    return number_format($number) . ' Uganda Shillings Only';
}
function bpr_date($value, string $fallback = '-'): string {
    $value = trim((string)($value ?? ''));
    $time = $value !== '' ? strtotime($value) : false;
    return $time ? date('d M Y', $time) : $fallback;
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) die('Invalid baptism record.');

bap_payment_ensure_columns($conn);

$stmt = $conn->prepare("
    SELECT b.*, m.full_name AS member_name, m.member_no
    FROM baptisms b
    LEFT JOIN members m ON m.id = b.member_id
    WHERE b.id = ? LIMIT 1
");
if (!$stmt) die('Unable to load the baptism record.');
$stmt->bind_param('i', $id);
$stmt->execute();
$record = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$record) die('Baptism record not found.');

$amountPaid = (float)($record['amount_paid'] ?? 0);
if ($amountPaid <= 0) {
    setFlash('No payment has been recorded for ' . trim((string)$record['candidate_name']) . ' yet, so there is no receipt. Record the payment under Edit first.', 'danger');
    redirect('index.php');
}

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
    die('PDF receipts are not available: Dompdf is not installed (vendor/autoload.php is missing).');
}
require_once $autoload;

$fee = (float)($record['fee_amount'] ?? 0);
$balance = bap_payment_balance($record);
$status = bap_payment_status($record);
$statusLabel = [
    'Paid' => 'PAID IN FULL',
    'Partial' => 'PART PAYMENT',
    'Waived' => 'BALANCE WAIVED',
    'No Fee' => 'PAID',
][$status] ?? 'PAID';
$statusClass = $status === 'Partial' ? 'status partial' : 'status';

$baptismNo = trim((string)($record['baptism_no'] ?? ''));
$receiptNo = 'BFR-' . ($baptismNo !== '' ? preg_replace('/^BAP-?/i', '', $baptismNo) : str_pad((string)$id, 5, '0', STR_PAD_LEFT));
$parents = implode(' & ', array_filter([trim((string)($record['parent_father'] ?? '')), trim((string)($record['parent_mother'] ?? ''))]));
$payer = $parents !== '' ? $parents : (trim((string)($record['member_name'] ?? '')) ?: trim((string)$record['candidate_name']));
$reference = trim((string)($record['payment_reference'] ?? ''));
$brand = receipt_brand($conn);

$html = '<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
@page { margin: 24px; }
body { font-family: DejaVu Sans, Arial, sans-serif; color:#111827; font-size:12px; }
.receipt { border:1px solid #d1d5db; padding:22px; position:relative; min-height:680px; }
.content { position:relative; z-index:1; }
.header { display:table; width:100%; border-bottom:3px solid #4a1e8f; padding-bottom:14px; margin-bottom:18px; }
.logo { display:table-cell; width:90px; vertical-align:top; }
.org { display:table-cell; vertical-align:top; }
.org h1 { margin:0; font-size:21px; color:#4a1e8f; }
.org p { margin:3px 0; color:#4b5563; }
.title { display:table-cell; width:210px; text-align:right; vertical-align:top; }
.title h2 { margin:0; font-size:22px; color:#4a1e8f; }
.title .no { margin-top:6px; font-weight:700; }
.status { display:inline-block; padding:5px 10px; border-radius:999px; background:#dcfce7; color:#166534; font-weight:700; margin-top:8px; }
.status.partial { background:#fef3c7; color:#92400e; }
.section-title { font-size:13px; font-weight:800; color:#4a1e8f; margin:18px 0 8px; border-bottom:1px solid #e5e7eb; padding-bottom:5px; }
.grid { display:table; width:100%; border-collapse:collapse; }
.row { display:table-row; }
.cell { display:table-cell; width:50%; padding:8px 10px; border:1px solid #e5e7eb; vertical-align:top; }
.label { display:block; font-size:10px; color:#6b7280; text-transform:uppercase; letter-spacing:.04em; margin-bottom:3px; }
.value { font-size:13px; font-weight:700; }
.amount-box { margin:18px 0; padding:18px; background:#f5f3ff; border:1px solid #ddd6fe; border-radius:10px; text-align:center; }
.amount-box .amount { font-size:30px; font-weight:900; color:#4a1e8f; margin-top:4px; }
.words { font-size:12px; color:#374151; margin-top:6px; }
.balance { color:#b45309; }
.note { margin-top:10px; padding:10px; border:1px solid #fde68a; background:#fffbeb; color:#92400e; }
.signatures { display:table; width:100%; margin-top:55px; }
.sig { display:table-cell; width:50%; padding-right:30px; }
.line { border-top:1px solid #111827; padding-top:6px; font-weight:700; }
.footer { position:absolute; bottom:18px; left:22px; right:22px; border-top:1px solid #e5e7eb; padding-top:8px; font-size:10px; color:#6b7280; text-align:center; }
' . receipt_brand_css() . '</style>
</head>
<body>
' . receipt_watermark_html($conn) . '
<div class="receipt">
  <div class="content">
    <div class="header">
      <div class="logo">' . receipt_logo_html($conn) . '</div>
      <div class="org">
        <h1>' . bpr_h($brand['name']) . '</h1>
        ' . ($brand['subtitle'] !== '' ? '<p>' . bpr_h($brand['subtitle']) . '</p>' : '') . '
        <p>Baptism fee payment receipt</p>
      </div>
      <div class="title">
        <h2>RECEIPT</h2>
        <div class="no">No: ' . bpr_h($receiptNo) . '</div>
        <div class="' . $statusClass . '">' . bpr_h($statusLabel) . '</div>
      </div>
    </div>

    <div class="section-title">Baptism Details</div>
    <div class="grid">
      <div class="row">
        <div class="cell"><span class="label">Candidate</span><span class="value">' . bpr_h($record['candidate_name']) . '</span></div>
        <div class="cell"><span class="label">Baptism No</span><span class="value">' . bpr_h($baptismNo ?: '-') . '</span></div>
      </div>
      <div class="row">
        <div class="cell"><span class="label">Baptism Type</span><span class="value">' . bpr_h($record['baptism_type'] ?: '-') . '</span></div>
        <div class="cell"><span class="label">Baptism Date</span><span class="value">' . bpr_h(bpr_date($record['baptism_date'])) . '</span></div>
      </div>
      <div class="row">
        <div class="cell"><span class="label">Received From</span><span class="value">' . bpr_h($payer) . '</span></div>
        <div class="cell"><span class="label">Member No</span><span class="value">' . bpr_h(($record['member_no'] ?? '') ?: '-') . '</span></div>
      </div>
    </div>

    <div class="section-title">Payment Details</div>
    <div class="grid">
      <div class="row">
        <div class="cell"><span class="label">Baptism Fee</span><span class="value">' . bpr_h(bpr_money($fee)) . '</span></div>
        <div class="cell"><span class="label">Balance</span><span class="value' . ($balance > 0 ? ' balance' : '') . '">' . bpr_h($status === 'Waived' ? 'Waived' : bpr_money($balance)) . '</span></div>
      </div>
      <div class="row">
        <div class="cell"><span class="label">Payment Method</span><span class="value">' . bpr_h(($record['payment_method'] ?? '') ?: '-') . '</span></div>
        <div class="cell"><span class="label">Transaction / Receipt Ref.</span><span class="value">' . bpr_h($reference !== '' ? $reference : '-') . '</span></div>
      </div>
      <div class="row">
        <div class="cell"><span class="label">Payment Date</span><span class="value">' . bpr_h(bpr_date($record['payment_date'] ?? '')) . '</span></div>
        <div class="cell"><span class="label">Issued On</span><span class="value">' . bpr_h(date('d M Y h:i A')) . '</span></div>
      </div>
    </div>

    <div class="amount-box">
      <div class="label">Amount Received' . ($status === 'Partial' ? ' To Date' : '') . '</div>
      <div class="amount">' . bpr_h(bpr_money($amountPaid)) . '</div>
      <div class="words">' . bpr_h(bpr_amount_words($amountPaid)) . '</div>
    </div>
    ' . ($status === 'Partial' ? '<div class="note">A balance of <strong>' . bpr_h(bpr_money($balance)) . '</strong> is still owed. The baptism certificate will be issued once the fee is paid in full.</div>' : '') . '

    <div class="signatures">
      <div class="sig"><div class="line">Received By / Treasurer</div></div>
      <div class="sig"><div class="line">Authorized Signature</div></div>
    </div>
  </div>
  <div class="footer">This is a computer-generated receipt. Thank you for supporting the church work.</div>
</div>
</body>
</html>';

$options = new Dompdf\Options();
$options->set('isRemoteEnabled', true);
$options->set('isHtml5ParserEnabled', true);
$options->set('defaultFont', 'DejaVu Sans');

$dompdf = new Dompdf\Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();
$dompdf->stream('baptism-fee-receipt-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $receiptNo) . '.pdf', ['Attachment' => false]);
exit;
