<?php
declare(strict_types=1);
$pageTitle = 'Word for Today';
require_once __DIR__ . '/../config/config.php';
requireLogin();
require_once __DIR__ . '/../includes/member-content-functions.php';
require_once __DIR__ . '/../includes/member-feed.php';

// "Amen, I have read it" on this page and the home page.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (member_csrf_ok()) {
        mc_mark_word_read($conn, current_member_id());
    }
    redirect(BASE_URL . (($_POST['back'] ?? '') === 'home' ? 'dashboard.php' : 'member/daily-word.php'));
}

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../includes/member-word-card.php';
require_permission('member.worship.view');

$verses = mc_dashboard_verses($conn, 31);
$today = array_shift($verses);
$reading = mc_word_reading($conn, current_member_id());
include __DIR__ . '/../includes/sidebar.php';
?>
<div class="main-content"><?php include __DIR__ . '/../includes/topbar.php'; ?><div class="content-area">
<div class="page-header"><div><h2><i class="fas fa-book-bible"></i> Word for Today</h2><p class="text-muted">Read it, think about it, and pray with it today.</p></div></div>
<?php member_word_card($today, $reading, mc_word_amen($conn, current_member_id()), false); ?>
<?php if ($reading): ?>
<h3 class="mh-title" id="progress">My progress</h3>
<?php mp_render_stats([
    ['label' => 'Days in a row', 'value' => $reading['streak'], 'icon' => 'fa-fire'],
    ['label' => 'Read this week', 'value' => count(array_filter($reading['week'], fn($d) => $d['read'])), 'icon' => 'fa-calendar-week'],
    ['label' => 'Read this month', 'value' => $reading['month'], 'icon' => 'fa-calendar-days'],
    ['label' => 'Days read in all', 'value' => $reading['total'], 'icon' => 'fa-book-bible'],
]); ?>
<p class="mw-privacy">Tap "Amen, I have read it" each day to record your reading. Your church leaders can see which days you read, so they can encourage you.</p>
<?php endif; ?>
<?php if ($verses): ?><h3 class="mh-title">More verses</h3><?php endif; ?>
<?php foreach ($verses as $verse): ?>
<details class="word-card">
    <summary><?= mp_h($verse['reference']) ?><?php if ($verse['display_date']): ?> <span><?= mp_h(mp_date($verse['display_date'])) ?></span><?php endif; ?></summary>
    <blockquote><?= mp_h($verse['verse_text']) ?></blockquote>
    <p class="word-ref"><span><?= mp_h($verse['translation']) ?></span></p>
    <?php if ($verse['reflection'] !== ''): ?><h4>Reflection</h4><p><?= nl2br(mp_h($verse['reflection'])) ?></p><?php endif; ?>
    <?php if ($verse['prayer_point'] !== ''): ?><h4>Prayer</h4><p><?= nl2br(mp_h($verse['prayer_point'])) ?></p><?php endif; ?>
</details>
<?php endforeach; ?>
</div></div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
