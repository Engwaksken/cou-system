<?php
declare(strict_types=1);

/** Daily Word reading for leaders: totals per zone, then the members of one zone. */
require_once '../config/config.php';
require_once '../includes/member-content-functions.php';
requireLogin();
require_permission('word_reading.view');

$pageTitle = 'Daily Word Reading';
$e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$periods = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];
$period = isset($periods[(int)($_GET['days'] ?? 0)]) ? (int)$_GET['days'] : 7;
$ready = access_table_exists($conn, 'member_word_reads');
$report = $ready ? mc_reading_by_zone($conn, $period) : null;
$zoneId = isset($_GET['zone']) ? (int)$_GET['zone'] : null;
$zone = null;
foreach ($report['zones'] ?? [] as $z) if ($z['id'] === $zoneId) $zone = $z;
$members = $zone ? mc_reading_members($conn, $zone['id'], $report['from']) : [];
$link = static fn(int $days, ?int $zone): string => '?' . http_build_query(['days' => $days] + ($zone === null ? [] : ['zone' => $zone]));
$percent = static fn(int $part, int $whole): int => $whole > 0 ? (int)round($part / $whole * 100) : 0;

require_once '../includes/header.php';
require_once '../includes/sidebar.php';
?>
<link rel="stylesheet" href="../assets/css/church-admin.css"><link rel="stylesheet" href="../assets/css/word-reading.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/word-reading.css') ?>">
<div class="main-content"><?php include '../includes/topbar.php'; ?><div class="content-area">
<div class="church-page-head">
    <div><h2><i class="fas fa-book-open-reader"></i> Daily Word Reading<?= $zone ? ': ' . $e($zone['name']) : '' ?></h2><p>A day counts when a member taps "Amen, I have read it" on the Word for Today.</p></div>
    <?php if ($zone): ?><a class="btn btn-outline-primary" href="<?= $e($link($period, null)) ?>"><i class="fas fa-arrow-left"></i> All zones</a><?php endif; ?>
</div>
<?php if (!$ready): ?>
<div class="alert alert-warning"><strong>Setup required.</strong> Run <code>database/member_word_reads.sql</code> to record reading days.</div>
<?php else:
    $total = $zone ?? $report['total'];
    $days = $report['days'];
?>
<nav class="wr-periods" aria-label="Period"><?php foreach ($periods as $d => $label): ?><a href="<?= $e($link($d, $zone['id'] ?? null)) ?>"<?= $d === $period ? ' class="active" aria-current="true"' : '' ?>><?= $label ?></a><?php endforeach; ?></nav>
<?php if ($days < $period): ?><p class="wr-note"><i class="fas fa-circle-info"></i> Reading has been recorded since <?= $e(date('j F Y', strtotime($report['from']))) ?>, so percentages are worked out over <?= $days ?> day<?= $days === 1 ? '' : 's' ?>.</p><?php endif; ?>

<div class="stats-grid module-stats-grid">
    <?php foreach ([
        ['fa-users', number_format($total['members']), 'Active members'],
        ['fa-check', number_format($total['today']) . ' (' . $percent($total['today'], $total['members']) . '%)', 'Read today'],
        ['fa-book-bible', number_format($total['readers']) . ' (' . $percent($total['readers'], $total['members']) . '%)', 'Read at least once'],
        ['fa-seedling', number_format($total['members'] - $total['readers']), 'Not yet reading'],
    ] as [$icon, $value, $label]): ?>
    <div class="stat-card"><div class="stat-icon"><i class="fas <?= $icon ?>"></i></div><div><div class="stat-value"><?= $value ?></div><div class="stat-label"><?= $label ?></div></div></div>
    <?php endforeach; ?>
</div>

<?php if (!$zone): $peak = max(1, max($report['daily'])); ?>
<section class="church-card wr-card">
    <h3>Members who read each day</h3>
    <div class="wr-chart" role="img" aria-label="Members who read each day. Highest: <?= max($report['daily']) ?>. Today: <?= (int)$total['today'] ?>.">
        <span class="wr-peak"><?= $peak ?></span>
        <?php foreach ($report['daily'] as $date => $count): ?><div class="wr-day" tabindex="0" data-tip="<?= $e(date('D j M', strtotime($date)) . ': ' . $count . ($count === 1 ? ' member' : ' members')) ?>"><i style="height:<?= round($count / $peak * 100, 1) ?>%"></i></div><?php endforeach; ?>
    </div>
    <div class="wr-axis"><span><?= $e(date('j M', strtotime((string)array_key_first($report['daily'])))) ?></span><span>Today</span></div>
</section>

<section class="church-card wr-card">
    <h3>By zone</h3>
    <p class="wr-help">Zones that need the most encouragement come first. Reading rate is the share of possible days that were read: 100% means every member read every day.</p>
    <div class="church-table-wrap"><table class="church-table wr-table">
        <thead><tr><th>Zone</th><th>Reading rate</th><th>Members</th><th>Read today</th><th>Read at least once</th><th>Not yet reading</th><th>No login</th><th><span class="wr-sr">Open</span></th></tr></thead>
        <tbody><?php foreach ($report['zones'] as $z): ?>
        <tr>
            <td data-label="Zone"><div><a href="<?= $e($link($period, $z['id'])) ?>"><b><?= $e($z['name']) ?></b></a><?php if ($z['leader'] !== ''): ?><small>Leader: <?= $e($z['leader']) ?></small><?php endif; ?></div></td>
            <td data-label="Reading rate"><?php if ($z['members']): ?><div class="wr-rate"><span><i style="width:<?= $z['rate'] ?>%"></i></span><b><?= $z['rate'] ?>%</b></div><?php else: ?>-<?php endif; ?></td>
            <td data-label="Members"><?= number_format($z['members']) ?></td>
            <td data-label="Read today"><?= number_format($z['today']) ?></td>
            <td data-label="Read at least once"><?= number_format($z['readers']) ?> (<?= $percent($z['readers'], $z['members']) ?>%)</td>
            <td data-label="Not yet reading"><?= number_format($z['members'] - $z['readers']) ?></td>
            <td data-label="No login"><?= number_format($z['no_login']) ?></td>
            <td><a class="btn btn-sm btn-outline-primary" href="<?= $e($link($period, $z['id'])) ?>">See members</a></td>
        </tr>
        <?php endforeach; ?></tbody>
    </table></div>
</section>
<?php else: ?>
<section class="church-card wr-card">
    <div class="wr-head"><h3>Members</h3><?php if ($zone['id'] > 0 && current_user_can('bulk_messages.view')): ?><a class="btn btn-primary btn-sm" href="../bulk_messages/index.php?zone=<?= $zone['id'] ?>"><i class="fas fa-paper-plane"></i> Message this zone</a><?php endif; ?></div>
    <p class="wr-help">Members who have read the least come first. Use this to encourage them, not to compare them.</p>
    <div class="church-table-wrap"><table class="church-table wr-table">
        <thead><tr><th>Member</th><th>Days read</th><th>Read today</th><th>Last read</th><th>Phone</th></tr></thead>
        <tbody><?php foreach ($members as $m): $rate = min(100, $percent((int)$m['days_read'], $days)); ?>
        <tr>
            <td data-label="Member"><div><b><?= $e($m['full_name']) ?></b><small><?= $e($m['member_no']) ?><?= $m['has_login'] ? '' : ' · No login yet' ?></small></div></td>
            <td data-label="Days read"><div class="wr-rate"><span><i style="width:<?= $rate ?>%"></i></span><b><?= (int)$m['days_read'] ?> of <?= $days ?></b></div></td>
            <td data-label="Read today"><?= $m['read_today'] ? '<span class="church-badge church-badge-success"><i class="fas fa-check"></i> Yes</span>' : 'Not yet' ?></td>
            <td data-label="Last read"><?= $m['last_read'] ? $e(date('j M Y', strtotime($m['last_read']))) : 'Never' ?></td>
            <td data-label="Phone"><?= $m['phone'] ? '<a href="tel:' . $e(preg_replace('/[^+0-9]/', '', $m['phone'])) . '">' . $e($m['phone']) . '</a>' : '-' ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$members): ?><tr><td colspan="5" class="church-empty">There are no active members here.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<?php endif; ?>
<?php endif; ?>
</div></div>
<?php require_once '../includes/footer.php'; ?>
