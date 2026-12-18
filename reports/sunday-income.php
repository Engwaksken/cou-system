<?php
declare(strict_types=1);

/*
 * Money received, grouped by day, for the Church Support Fund and the warden's weekly report.
 * Each source is read only when its table exists, so a missing module does not break the reports.
 */

const CHURCH_SUPPORT_FUND_RATE = 0.10;

function si_table_exists(mysqli $conn, string $table): bool
{
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $stmt = $conn->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    if (!$stmt) return $cache[$table] = false;
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $cache[$table] = $n > 0;
}

/**
 * [date => total] of one amount column between two dates. With $bySunday each amount is added to the
 * Sunday that ends its week (Monday to Sunday), so weekday income counts towards the following Sunday.
 */
function si_daily(mysqli $conn, string $table, string $amount, string $date, string $from, string $to, bool $bySunday): array
{
    if (!si_table_exists($conn, $table)) return [];
    $day = $bySunday
        ? "DATE_ADD(DATE(`$date`), INTERVAL MOD(8 - DAYOFWEEK(`$date`), 7) DAY)"
        : "DATE(`$date`)";
    $stmt = $conn->prepare("SELECT $day d, COALESCE(SUM(`$amount`),0) t FROM `$table` WHERE DATE(`$date`) BETWEEN ? AND ? GROUP BY d");
    if (!$stmt) return [];
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($row = $res->fetch_assoc()) $out[(string)$row['d']] = (float)$row['t'];
    $stmt->close();
    return $out;
}

/** Labels of the Sunday income sources, in report order. */
function sunday_income_sources(): array
{
    return [
        'collection'   => 'Collection (Loose)',
        'offertory'    => 'Offertory (Envelope)',
        'tithe'        => 'Tithe',
        'thanksgiving' => 'Thanksgiving',
        'pledges'      => 'Pledges',
    ];
}

/** [first Sunday on or after $from, last Sunday on or before $to], or null when the range has no Sunday. */
function si_sunday_bounds(string $from, string $to): ?array
{
    $first = new DateTimeImmutable($from);
    if ((int)$first->format('w') !== 0) $first = $first->modify('next sunday');
    $last = new DateTimeImmutable($to);
    if ((int)$last->format('w') !== 0) $last = $last->modify('last sunday');
    return $first <= $last ? [$first, $last] : null;
}

/**
 * Income rows: ['date', 'collection', 'offertory', 'tithe', 'thanksgiving', 'pledges', 'total'].
 * With $bySunday there is one row for every Sunday in the range (even one with nothing recorded), and each
 * row holds the whole week that ends on that Sunday, Monday included. Income after the last Sunday in the
 * range belongs to the next Sunday, so it is left for the next period.
 */
function sunday_income_rows(mysqli $conn, string $from, string $to, bool $bySunday = true): array
{
    $dates = [];
    if ($bySunday) {
        $bounds = si_sunday_bounds($from, $to);
        if ($bounds === null) return [];
        [$firstSunday, $lastSunday] = $bounds;
        for ($day = $firstSunday; $day <= $lastSunday; $day = $day->modify('+7 days')) $dates[$day->format('Y-m-d')] = true;
        $from = $firstSunday->modify('-6 days')->format('Y-m-d');
        $to = $lastSunday->format('Y-m-d');
    }

    $parts = [
        'collection'   => si_daily($conn, 'offertory', 'loose_total', 'service_date', $from, $to, $bySunday),
        'offertory'    => si_daily($conn, 'offertory', 'envelope_total', 'service_date', $from, $to, $bySunday),
        'tithe'        => si_daily($conn, 'tithe', 'amount', 'tithe_date', $from, $to, $bySunday),
        'thanksgiving' => si_daily($conn, 'thanksgiving', 'amount', 'thanksgiving_date', $from, $to, $bySunday),
        'pledges'      => si_daily($conn, 'pledge_payments', 'amount', 'paid_on', $from, $to, $bySunday),
    ];
    // Offertory rows whose total differs from envelope + loose (an "other" amount): count the difference as collection.
    $offTotal = si_daily($conn, 'offertory', 'total_amount', 'service_date', $from, $to, $bySunday);
    foreach ($offTotal as $d => $t) {
        $diff = $t - ($parts['collection'][$d] ?? 0) - ($parts['offertory'][$d] ?? 0);
        if (abs($diff) > 0.004) $parts['collection'][$d] = ($parts['collection'][$d] ?? 0) + $diff;
    }

    foreach ($parts as $series) foreach ($series as $d => $_) $dates[$d] = true;
    ksort($dates);

    $rows = [];
    foreach (array_keys($dates) as $d) {
        $row = ['date' => $d, 'total' => 0.0];
        foreach ($parts as $key => $series) {
            $row[$key] = (float)($series[$d] ?? 0);
            $row['total'] += $row[$key];
        }
        $rows[] = $row;
    }
    return $rows;
}

function si_valid_date(string $value, string $fallback): string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return ($dt && $dt->format('Y-m-d') === $value) ? $value : $fallback;
}

/** Streams $html as a PDF download. */
function si_stream_pdf(string $html, string $filename, string $orientation = 'portrait'): void
{
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!is_file($autoload)) die('Run: composer install');
    require_once $autoload;
    $options = new \Dompdf\Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('isRemoteEnabled', true);
    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', $orientation);
    $dompdf->render();
    $dompdf->stream($filename);
    exit;
}
