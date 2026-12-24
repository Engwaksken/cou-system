<?php
declare(strict_types=1);

/** Devotionals, weekly readings, Bible studies and discipleship lessons published by the church's leaders. */
$pageTitle = 'Grow in Faith';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/fellowship-functions.php';
require_once __DIR__ . '/../includes/member-feed.php';
require_permission('member.worship.view');

$tab = isset(FAITH_TYPES[$_GET['tab'] ?? '']) ? (string)$_GET['tab'] : 'devotional';
$type = FAITH_TYPES[$tab];
$items = fw_faith_items($conn, current_member_id(), $tab);
$groups = [];
foreach ($items as $item) $groups[$type['dated'] ? '' : ($item['series'] ?: 'Lessons')][] = $item;
include __DIR__ . '/../includes/sidebar.php';
?>
<div class="main-content"><?php include __DIR__ . '/../includes/topbar.php'; ?><div class="content-area">
<div class="mh-greet"><div><h2>Grow in Faith</h2><p>Read, think about it, pray, and live it out.</p></div></div>
<nav class="mf-chips" aria-label="What to read"><?php foreach (FAITH_TYPES as $key => $t): ?><a href="?tab=<?= $key ?>"<?= $key === $tab ? ' class="active" aria-current="page"' : '' ?>><?= mf_e($t['label']) ?></a><?php endforeach; ?></nav>
<div class="mf-feed mf-narrow">
<?php foreach ($groups as $series => $lessons): ?>
    <?php if ($series !== ''): $done = count(array_filter($lessons, fn($l) => $l['amen']['mine'] ?? false)); ?>
    <div class="mf-series"><h3><?= mf_e($series) ?></h3><p><?= $done === count($lessons) ? 'You have finished these lessons. Well done!' : $done . ' of ' . count($lessons) . ' finished. Tap Amen when you finish a lesson.' ?></p><progress max="<?= count($lessons) ?>" value="<?= $done ?>" aria-label="Lessons finished"></progress></div>
    <?php endif; ?>
    <?php foreach ($lessons as $item) member_faith_post($item); ?>
<?php endforeach; ?>
<?php if (!$items): ?><div class="mf-empty"><i class="fas <?= $type['icon'] ?>" aria-hidden="true"></i><h3>Nothing here yet</h3><p><?= mf_e($type['empty']) ?></p><a class="btn btn-primary" href="<?= mf_e(BASE_URL . 'member/daily-word.php') ?>">Read the Word for Today</a></div><?php endif; ?>
</div>
</div></div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
