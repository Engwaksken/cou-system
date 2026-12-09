<?php
declare(strict_types=1);

/**
 * Baptism fee tracking.
 *
 * A baptism certificate can only be produced when the record's fee is settled:
 * the fee is paid in full, the fee was waived, or no fee applies (fee of 0,
 * which is also the value every record created before fee tracking gets).
 */

const BAPTISM_PAYMENT_METHODS = ['Cash', 'Mobile Money', 'Bank', 'Cheque', 'Other'];

function bap_payment_ensure_columns(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $columns = [
        'fee_amount'        => "DECIMAL(12,2) NOT NULL DEFAULT 0",
        'amount_paid'       => "DECIMAL(12,2) NOT NULL DEFAULT 0",
        'fee_waived'        => "TINYINT(1) NOT NULL DEFAULT 0",
        'payment_method'    => "VARCHAR(40) NULL",
        'payment_reference' => "VARCHAR(100) NULL",
        'payment_date'      => "DATE NULL",
    ];

    $existing = [];
    $res = $conn->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'baptisms'");
    if (!$res) return;
    while ($row = $res->fetch_row()) $existing[(string)$row[0]] = true;
    $res->close();
    if (!$existing) return;

    foreach ($columns as $name => $definition) {
        if (!isset($existing[$name])) {
            $conn->query("ALTER TABLE baptisms ADD COLUMN `{$name}` {$definition}");
        }
    }
}

/** SQL expression giving the payment status of baptism row alias `b`. */
function bap_payment_status_sql(string $alias = 'b'): string
{
    return "CASE
        WHEN {$alias}.fee_waived = 1 THEN 'Waived'
        WHEN {$alias}.fee_amount <= 0 THEN 'No Fee'
        WHEN {$alias}.amount_paid >= {$alias}.fee_amount THEN 'Paid'
        WHEN {$alias}.amount_paid > 0 THEN 'Partial'
        ELSE 'Unpaid'
    END";
}

function bap_payment_status(array $row): string
{
    $fee = (float)($row['fee_amount'] ?? 0);
    $paid = (float)($row['amount_paid'] ?? 0);
    if ((int)($row['fee_waived'] ?? 0) === 1) return 'Waived';
    if ($fee <= 0) return 'No Fee';
    if ($paid >= $fee) return 'Paid';
    if ($paid > 0) return 'Partial';
    return 'Unpaid';
}

function bap_payment_allows_certificate(array $row): bool
{
    return in_array(bap_payment_status($row), ['Waived', 'No Fee', 'Paid'], true);
}

function bap_payment_balance(array $row): float
{
    if ((int)($row['fee_waived'] ?? 0) === 1) return 0.0;
    return max(0.0, (float)($row['fee_amount'] ?? 0) - (float)($row['amount_paid'] ?? 0));
}

/** Adds derived payment fields to a baptism row for the JSON API. */
function bap_payment_decorate(array $row): array
{
    $row['payment_status'] = bap_payment_status($row);
    $row['payment_balance'] = bap_payment_balance($row);
    $row['certificate_allowed'] = bap_payment_allows_certificate($row);
    return $row;
}

/**
 * Reads and validates payment input. Throws on invalid input.
 * @return array{fee_amount: float, amount_paid: float, fee_waived: int, payment_method: ?string, payment_reference: ?string, payment_date: ?string}
 */
function bap_payment_from_input(array $data): array
{
    $fee = trim((string)($data['fee_amount'] ?? ''));
    $paid = trim((string)($data['amount_paid'] ?? ''));
    $feeAmount = $fee === '' ? 0.0 : (float)$fee;
    $amountPaid = $paid === '' ? 0.0 : (float)$paid;

    if (($fee !== '' && !is_numeric($fee)) || ($paid !== '' && !is_numeric($paid))) {
        throw new Exception('Fee and amount paid must be numbers.');
    }
    if ($feeAmount < 0 || $amountPaid < 0) {
        throw new Exception('Fee and amount paid cannot be negative.');
    }

    $method = trim((string)($data['payment_method'] ?? ''));
    if ($method !== '' && !in_array($method, BAPTISM_PAYMENT_METHODS, true)) {
        throw new Exception('Invalid payment method selected.');
    }

    $reference = trim((string)($data['payment_reference'] ?? ''));
    if (mb_strlen($reference) > 100) {
        throw new Exception('Payment reference must be 100 characters or fewer.');
    }

    $date = trim((string)($data['payment_date'] ?? ''));
    if ($date !== '') {
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            throw new Exception('Payment date is not a valid date.');
        }
    }
    if ($date === '' && $amountPaid > 0) {
        $date = date('Y-m-d');
    }

    return [
        'fee_amount' => round($feeAmount, 2),
        'amount_paid' => round($amountPaid, 2),
        'fee_waived' => !empty($data['fee_waived']) ? 1 : 0,
        'payment_method' => $method !== '' ? $method : null,
        'payment_reference' => $reference !== '' ? $reference : null,
        'payment_date' => $date !== '' ? $date : null,
    ];
}

function bap_payment_save(mysqli $conn, int $id, array $payment): void
{
    $stmt = $conn->prepare("UPDATE baptisms SET fee_amount = ?, amount_paid = ?, fee_waived = ?, payment_method = ?, payment_reference = ?, payment_date = ? WHERE id = ?");
    if (!$stmt) {
        throw new Exception('Prepare failed: ' . $conn->error);
    }
    $stmt->bind_param(
        'ddisssi',
        $payment['fee_amount'],
        $payment['amount_paid'],
        $payment['fee_waived'],
        $payment['payment_method'],
        $payment['payment_reference'],
        $payment['payment_date'],
        $id
    );
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new Exception('Saving payment failed: ' . $error);
    }
    $stmt->close();
}
