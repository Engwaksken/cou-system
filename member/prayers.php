<?php
declare(strict_types=1);
$pageTitle = 'Prayer Guide';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/member-content-functions.php';
require_once __DIR__ . '/../includes/member-feed.php';
require_permission('member.worship.view');

$prayers = mc_prayers($conn);
$now = mc_prayer_now($conn, $prayers);
$amens = mc_amens($conn, current_member_id(), 'prayer', array_column($prayers, 'key'));
$categories = array_values(array_unique(array_column($prayers, 'category')));
$hour = (int)church_now()->format('G');
$time = $hour >= 4 && $hour < 11 ? ['morning', 'Good morning. Begin with God.'] : ($hour >= 11 && $hour < 17 ? ['day', 'Take a moment to pray.'] : ['evening', 'End your day with God.']);
include __DIR__ . '/../includes/sidebar.php';

$shareText = static fn(array $p): string => $p['title'] . "\n\n" . $p['text'] . ($p['reference'] !== '' ? "\n\n" . $p['reference'] : '');
?>
<div class="main-content"><?php include __DIR__ . '/../includes/topbar.php'; ?><div class="content-area">
<section class="mp-now mp-now-<?= $time[0] ?>">
    <span class="mw-tag"><i class="fas <?= $time[0] === 'evening' ? 'fa-moon' : 'fa-sun' ?>" aria-hidden="true"></i> <?= mf_e($time[1]) ?></span>
    <h2><?= mf_e($now['title']) ?></h2>
    <p><?= mf_e(mb_strimwidth(preg_replace('/\s+/', ' ', $now['text']), 0, 150, '…')) ?></p>
    <button type="button" class="mp-start" data-pray="<?= mf_e($now['key']) ?>"><i class="fas fa-hands-praying" aria-hidden="true"></i> Pray now</button>
    <a class="mh-times" href="<?= mf_e(BASE_URL . 'member/notifications.php') ?>"><i class="fas fa-bell" aria-hidden="true"></i> My prayer times</a>
</section>

<div class="mf-chips" role="group" aria-label="Show prayers for">
    <button type="button" class="active" data-prayer-filter="" aria-pressed="true">All</button>
    <?php foreach ($categories as $category): ?><button type="button" data-prayer-filter="<?= mf_e($category) ?>" aria-pressed="false"><?= mf_e($category) ?></button><?php endforeach; ?>
</div>

<div class="mp-grid">
<?php foreach ($prayers as $p): [$icon, $tone] = mc_prayer_look($p['category']); ?>
    <article class="mp-card tone-<?= $tone ?>" data-category="<?= mf_e($p['category']) ?>">
        <button type="button" class="mp-open" data-pray="<?= mf_e($p['key']) ?>">
            <span class="mp-icon"><i class="fas <?= $icon ?>" aria-hidden="true"></i></span>
            <span class="mp-category"><?= mf_e($p['category']) ?></span>
            <strong><?= mf_e($p['title']) ?></strong>
            <span class="mp-preview"><?= mf_e(preg_replace('/\s+/', ' ', $p['text'])) ?></span>
        </button>
        <footer><?php member_amen_button('prayer', $p['key'], $amens[$p['key']] ?? null); member_share_button($shareText($p)); member_note_button($p['title']); ?></footer>
        <template data-prayer="<?= mf_e($p['key']) ?>"><small><?= mf_e($p['category']) ?></small><h2><?= mf_e($p['title']) ?></h2><div class="mp-words"><?= nl2br(mf_e($p['text'])) ?></div><?php if ($p['reference'] !== ''): ?><p class="mp-ref"><i class="fas fa-book-bible" aria-hidden="true"></i> <?= mf_e($p['reference']) ?></p><?php endif; ?><div class="mp-tools"><?php member_share_button($shareText($p), 'mw-pill'); member_note_button($p['title'], 'mw-pill', 'Write a note'); ?></div></template>
    </article>
<?php endforeach; ?>
</div>
</div></div>
<dialog class="mp-dialog" id="prayerDialog" aria-label="Prayer">
    <button type="button" class="mp-close" data-close-prayer aria-label="Close"><i class="fas fa-xmark" aria-hidden="true"></i></button>
    <p class="mp-still">Be still. Breathe slowly, then pray.</p>
    <div id="prayerDialogBody"></div>
    <button type="button" class="mp-start" data-finish-prayer>Amen</button>
</dialog>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
