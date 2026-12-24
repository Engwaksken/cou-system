<?php
declare(strict_types=1);
$pageTitle = 'Service Summaries';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../includes/member-content-functions.php';
require_once __DIR__ . '/../includes/member-feed.php';
require_permission('member.services.view');

$summaries = mc_service_summaries($conn, current_member_id(), 50);
$amens = mc_amens($conn, current_member_id(), 'summary', array_map(fn($s) => (string)$s['id'], $summaries));
$stats = [
    ['label' => 'Messages to read', 'value' => count($summaries), 'icon' => 'fa-book-open'],
    ['label' => 'This month', 'value' => count(array_filter($summaries, fn($s) => str_starts_with($s['service_date'], church_now()->format('Y-m')))), 'icon' => 'fa-calendar-day'],
    ['label' => 'Preachers', 'value' => count(array_unique(array_filter(array_map(fn($s) => mb_strtolower($s['preacher']), $summaries)))), 'icon' => 'fa-user-tie'],
    ['label' => 'With a recording', 'value' => count(array_filter($summaries, fn($s) => $s['recording_url'] !== '')), 'icon' => 'fa-circle-play'],
];
include __DIR__ . '/../includes/sidebar.php';
?>
<div class="main-content"><?php include __DIR__ . '/../includes/topbar.php'; ?><div class="content-area">
<div class="mh-greet"><div><h2>Service Summaries</h2><p>What we heard on Sunday, and how to live it through the week.</p></div></div>
<?php if (!$summaries): ?>
<div class="mf-empty"><i class="fas fa-church" aria-hidden="true"></i><h3>No summaries yet</h3><p>The message from each service will appear here once it is published.</p><a class="btn btn-primary" href="<?= mf_e(BASE_URL . 'member/daily-word.php') ?>">Read the Word for Today</a></div>
<?php else: mp_render_stats($stats); ?>
<div class="mf-layout">
    <div class="mf-feed">
        <?php foreach ($summaries as $s) member_service_post($s, $amens[(string)$s['id']] ?? null); ?>
        <p class="mh-empty" data-no-match hidden>No message matches your search.</p>
    </div>
    <aside class="mf-aside">
        <div class="mh-panel">
            <label class="mf-search"><i class="fas fa-magnifying-glass" aria-hidden="true"></i><input type="search" data-feed-search placeholder="Theme, preacher or reading" aria-label="Search the messages"></label>
            <ul class="mh-list"><?php foreach (array_slice($summaries, 0, 8) as $s): ?>
                <li><div class="mh-date"><b><?= date('j', strtotime($s['service_date'])) ?></b><span><?= date('M', strtotime($s['service_date'])) ?></span></div><div><a href="#service-<?= (int)$s['id'] ?>"><strong><?= mf_e($s['theme'] !== '' ? $s['theme'] : $s['title']) ?></strong></a><small><?= mf_e($s['preacher']) ?></small></div></li>
            <?php endforeach; ?></ul>
        </div>
    </aside>
</div>
<?php endif; ?>
</div></div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
