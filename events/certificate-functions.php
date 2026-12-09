<?php
declare(strict_types=1);

function event_certificate_ensure_tables(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS event_attendance (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        event_id INT NOT NULL,
        member_id INT NOT NULL,
        attended TINYINT(1) NOT NULL DEFAULT 0,
        marked_by INT NULL,
        marked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_event_attendee (event_id, member_id),
        KEY idx_event_attendance_member (member_id, attended)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS event_certificates (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        event_id INT NOT NULL,
        member_id INT NOT NULL,
        certificate_no VARCHAR(80) NOT NULL,
        certificate_name VARCHAR(180) NOT NULL,
        issued_by INT NULL,
        issued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_event_member_certificate (event_id, member_id),
        UNIQUE KEY uq_event_certificate_no (certificate_no),
        KEY idx_event_cert_member (member_id, issued_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    event_certificate_ensure_payment_columns($conn);
}

/**
 * Event fees: an event with participation_fee 0 is free. For a paid event a member
 * gets a certificate only once they have paid the fee in full or the fee was waived.
 */
function event_certificate_ensure_payment_columns(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $wanted = [
        'events' => ['participation_fee' => 'DECIMAL(12,2) NOT NULL DEFAULT 0'],
        'event_attendance' => [
            'amount_paid' => 'DECIMAL(12,2) NOT NULL DEFAULT 0',
            'fee_waived' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'payment_reference' => 'VARCHAR(100) NULL',
        ],
    ];
    foreach ($wanted as $table => $columns) {
        $existing = [];
        $stmt = $conn->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        if (!$stmt) continue;
        $stmt->bind_param('s', $table); $stmt->execute(); $res = $stmt->get_result();
        while ($row = $res->fetch_row()) $existing[(string)$row[0]] = true;
        $stmt->close();
        if (!$existing) continue;
        foreach ($columns as $name => $definition) {
            if (!isset($existing[$name])) $conn->query("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$definition}");
        }
    }
}

/** SQL condition that is true when the attendee (alias ea) of event (alias e) may have a certificate. */
function event_certificate_paid_sql(string $event = 'e', string $attendance = 'ea'): string
{
    return "(COALESCE({$event}.participation_fee,0) <= 0 OR {$attendance}.fee_waived = 1 OR {$attendance}.amount_paid >= {$event}.participation_fee)";
}

/** Returns 'Free', 'Paid', 'Waived', 'Partial' or 'Unpaid'. */
function event_certificate_payment_status(float $fee, float $paid, bool $waived): string
{
    if ($fee <= 0) return 'Free';
    if ($waived) return 'Waived';
    if ($paid >= $fee) return 'Paid';
    return $paid > 0 ? 'Partial' : 'Unpaid';
}

function event_certificate_payment_allows(float $fee, float $paid, bool $waived): bool
{
    return in_array(event_certificate_payment_status($fee, $paid, $waived), ['Free', 'Paid', 'Waived'], true);
}

function event_certificate_tables_ready(mysqli $conn): bool
{
    $result = $conn->query("SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('event_attendance','event_certificates')");
    if (!$result) return false;
    $ready = (int)($result->fetch_row()[0] ?? 0) === 2;
    $result->close();
    return $ready;
}

function event_certificate_brand(mysqli $conn): array
{
    $brand = ['name' => defined('APP_NAME') ? APP_NAME : 'Church', 'subtitle' => '', 'logo' => ''];
    try {
        $result = $conn->query("SELECT setting_key,setting_value FROM site_settings WHERE setting_key IN ('site_name','site_subtitle','site_logo')");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $value = trim((string)$row['setting_value']);
                if ($row['setting_key'] === 'site_name' && $value !== '') $brand['name'] = $value;
                elseif ($row['setting_key'] === 'site_subtitle') $brand['subtitle'] = $value;
                elseif ($row['setting_key'] === 'site_logo') $brand['logo'] = $value;
            }
            $result->close();
        }
    } catch (Throwable $e) { error_log('[event certificate branding] ' . $e->getMessage()); }
    return $brand;
}

function event_certificate_setting(mysqli $conn, string $key, string $default = ''): string
{
    if (!event_certificate_table_exists($conn, 'site_settings')) return $default;
    $stmt = $conn->prepare('SELECT setting_value FROM site_settings WHERE setting_key=? LIMIT 1');
    if (!$stmt) return $default;
    $stmt->bind_param('s',$key);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
    $value = trim((string)($row['setting_value'] ?? ''));
    return $value !== '' ? $value : $default;
}

function event_certificate_save_setting(mysqli $conn, string $key, string $value): void
{
    if (!event_certificate_table_exists($conn, 'site_settings')) {
        $conn->query("CREATE TABLE site_settings (id INT AUTO_INCREMENT PRIMARY KEY, setting_key VARCHAR(100) NOT NULL UNIQUE, setting_value TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $stmt = $conn->prepare('INSERT INTO site_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_at=CURRENT_TIMESTAMP');
    $stmt->bind_param('ss',$key,$value);$stmt->execute();$stmt->close();
}

function event_certificate_table_exists(mysqli $conn, string $table): bool
{
    $stmt=$conn->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? LIMIT 1');
    if(!$stmt)return false;$stmt->bind_param('s',$table);$stmt->execute();$found=(bool)$stmt->get_result()->fetch_row();$stmt->close();return $found;
}

function event_certificate_logo_src(string $path): string
{
    if ($path === '') return '';
    if (preg_match('~^https?://~i', $path)) return $path;
    $relative = ltrim($path, '/');
    $absolute = __DIR__ . '/../' . $relative;
    if (is_file($absolute)) {
        $data = @file_get_contents($absolute);
        if ($data !== false) return 'data:' . (function_exists('mime_content_type') ? (mime_content_type($absolute) ?: 'image/png') : 'image/png') . ';base64,' . base64_encode($data);
    }
    return rtrim(BASE_URL, '/') . '/' . $relative;
}

function event_certificate_is_admin(): bool
{
    return in_array(strtolower(trim((string)($_SESSION['role'] ?? ''))), ['admin', 'administrator', 'super admin', 'super_admin'], true);
}
