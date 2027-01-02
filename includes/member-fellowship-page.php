<?php
declare(strict_types=1);

/** The member's Testimonies and Prayer Requests pages, which work the same way. The page sets $kind to testimony or request. */
require_once __DIR__ . '/../config/config.php';
requireLogin();
require_permission('member.worship.view');
require_once __DIR__ . '/fellowship-functions.php';
require_once __DIR__ . '/member-feed.php';

$isTestimony = $kind === 'testimony';
$memberId = current_member_id();
$self = basename((string)$_SERVER['SCRIPT_NAME']);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!member_csrf_ok()) throw new RuntimeException('This page has been open for a long time. Please try again.');
        $set = (string)($_POST['set'] ?? '');
        if ($set !== '') {
            if (!fw_set_mine($conn, $memberId, $kind, (int)($_POST['id'] ?? 0), $set)) throw new RuntimeException('That is no longer available.');
            setFlash($set === 'Answered' ? 'Thanks be to God! Would you like to share it as a testimony?' : 'It has been withdrawn.');
        } else {
            fw_send($conn, $memberId, $kind, (string)($_POST['title'] ?? ''), (string)($_POST['body'] ?? ''), isset($_POST['show_name']), isset($_POST['share']));
            setFlash($isTestimony ? 'Thank you. A church leader will read it before it is shared.' : 'Your request has reached the church leaders. We are praying with you.');
        }
        redirect($self);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}

$pageTitle = $isTestimony ? 'Testimonies' : 'Prayer Requests';
$items = $isTestimony ? fw_testimonies($conn, $memberId) : fw_prayer_list($conn, $memberId);
$mine = fw_mine($conn, $memberId, $kind);
$old = static fn(string $key): string => mf_e($error !== '' ? (string)($_POST[$key] ?? '') : '');
require_once __DIR__ . '/header.php';
include __DIR__ . '/sidebar.php';
?>
<div class="main-content"><?php include __DIR__ . '/topbar.php'; ?><div class="content-area">
<?= showFlash() ?>
<div class="mh-greet"><div><h2><?= $pageTitle ?></h2><p><?= $isTestimony ? 'What God has done among us. Share yours to encourage others.' : 'Tell us what to pray for, and pray for one another.' ?></p></div><?php if ($memberId > 0): ?><button type="button" class="btn btn-primary" data-open-form aria-haspopup="dialog"><i class="fas fa-pen" aria-hidden="true"></i> <?= $isTestimony ? 'Share your testimony' : 'Ask for prayer' ?></button><?php endif; ?></div>
<div<?= $mine ? ' class="mf-layout"' : '' ?>>
    <div class="mf-feed">
        <?php foreach ($items as $item): ?>
        <article class="mf-post">
            <header><span class="mf-avatar" aria-hidden="true"><i class="fas <?= $isTestimony ? 'fa-comment-dots' : 'fa-hands-praying' ?>"></i></span><div><strong><?= mf_e($item['by']) ?></strong><small><?= mf_e(member_ago($item['date'])) ?></small></div></header>
            <h3><?= mf_e($item['title']) ?></h3>
            <?php if (!empty($item['answered'])): ?><p class="mf-readings"><i class="fas fa-circle-check" aria-hidden="true"></i> Answered. Thanks be to God!</p><?php endif; ?>
            <?php if ($item['body'] !== ''): ?><div class="mf-text" data-clamp><?= nl2br(mf_e($item['body'])) ?></div><?php endif; ?>
            <?php member_voice_player($kind, $item['id'], $item['voice_seconds']); ?>
            <footer><?php member_amen_button($kind, (string)$item['id'], $item['amen']); if ($isTestimony) member_share_button(trim($item['title'] . "\n\n" . $item['body'])); ?></footer>
        </article>
        <?php endforeach; if (!$items): ?>
        <div class="mf-empty"><i class="fas <?= $isTestimony ? 'fa-comment-dots' : 'fa-hands-praying' ?>" aria-hidden="true"></i><h3><?= $isTestimony ? 'Be the first to share' : 'The prayer list is empty' ?></h3><p><?= $isTestimony ? 'Testimonies appear here once a church leader has read them.' : 'Requests that members choose to share with the church appear here.' ?></p></div>
        <?php endif; ?>
    </div>
    <?php if ($mine): ?>
    <aside class="mf-aside">
        <div class="mh-panel mf-sent">
            <h3 class="mh-title"><?= $isTestimony ? 'My testimonies' : 'My requests' ?></h3>
            <?php foreach ($mine as $item): ?>
            <div class="mf-mine">
                <strong><?= mf_e($item['title']) ?></strong><small><?= mf_e($item['status_text'] . ' · ' . member_ago($item['date'])) ?></small>
                <?php member_voice_player($kind, $item['id'], $item['voice_seconds']); ?>
                <?php if ($item['reply'] !== ''): ?><p class="mf-reply"><b>From a church leader:</b> <?= nl2br(mf_e($item['reply'])) ?></p><?php endif; ?>
                <form method="post"><input type="hidden" name="csrf_token" value="<?= mf_e(member_csrf()) ?>"><input type="hidden" name="id" value="<?= $item['id'] ?>">
                    <?php if (!$isTestimony && $item['status'] !== 'Answered'): ?><button name="set" value="Answered">God answered</button><?php endif; ?><button name="set" value="Withdrawn">Withdraw</button></form>
            </div>
            <?php endforeach; ?>
        </div>
    </aside>
    <?php endif; ?>
</div>
<?php if ($memberId > 0): ?>
<dialog class="mf-dialog" id="fellowshipForm" aria-labelledby="fellowshipFormTitle"<?= $error !== '' ? ' data-open-now' : '' ?>>
    <form method="post" class="mf-form">
        <header><h2 id="fellowshipFormTitle"><?= $isTestimony ? 'Share your testimony' : 'Ask for prayer' ?></h2><button type="button" data-close-form aria-label="Close"><i class="fas fa-xmark" aria-hidden="true"></i></button></header>
        <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= mf_e($error) ?></div><?php endif; ?>
        <input type="hidden" name="csrf_token" value="<?= mf_e(member_csrf()) ?>">
        <label for="fwTitle">Title</label><input id="fwTitle" name="title" class="form-control" maxlength="180" required autofocus value="<?= $old('title') ?>" placeholder="<?= $isTestimony ? 'e.g. God healed my mother' : 'e.g. My exams' ?>">
        <label for="fwBody"><?= $isTestimony ? 'What happened?' : 'What should we pray for?' ?></label><textarea id="fwBody" name="body" class="form-control" rows="6" maxlength="5000" required><?= $old('body') ?></textarea>
        <?php if (!$isTestimony): ?><label class="mf-check"><input type="checkbox" name="share" value="1"<?= $error !== '' && isset($_POST['share']) ? ' checked' : '' ?>> <span>Put it on the church's prayer list. If you leave this empty, only the church leaders will read it.</span></label><?php endif; ?>
        <label class="mf-check"><input type="checkbox" name="show_name" value="1"<?= $error !== '' && isset($_POST['show_name']) ? ' checked' : '' ?>> <span>Show my name to other members</span></label>
        <button class="btn btn-primary"><?= $isTestimony ? 'Send testimony' : 'Send request' ?></button>
    </form>
</dialog>
<?php endif; ?>
</div></div>
<?php require_once __DIR__ . '/footer.php'; ?>
