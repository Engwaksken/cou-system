<?php
declare(strict_types=1);

/** Leaders review members' testimonies, and read and answer their prayer requests. */
require_once '../config/config.php';
require_once '../includes/fellowship-functions.php';
require_once '../includes/member-feed.php';
require_once '../church_admin/common.php';
requireLogin();
$tab = ($_GET['tab'] ?? 'testimonies') === 'requests' ? 'requests' : 'testimonies';
$isRequests = $tab === 'requests';
require_permission($isRequests ? 'prayer_requests.manage' : 'testimonies.manage');
$table = $isRequests ? 'member_prayer_requests' : 'member_testimonies';
$ready = mc_tables_ready($conn, [$table]);
$statuses = $isRequests ? ['Pending' => 'New', 'Praying' => 'Praying', 'Answered' => 'Answered'] : ['Pending' => 'To review', 'Approved' => 'Shared', 'Declined' => 'Not shared'];
$status = isset($statuses[$_GET['status'] ?? '']) ? (string)$_GET['status'] : 'Pending';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    try {
        ce_verify_csrf();
        $id = (int)($_POST['id'] ?? 0);
        $new = (string)($_POST['status'] ?? '');
        if ($id < 1 || !isset($statuses[$new])) throw new RuntimeException('Invalid request.');
        $uid = ce_user_id();
        if ($isRequests) {
            $reply = mc_post_text('reply', 'Reply', 3000) ?: null;
            $wall = isset($_POST['on_wall']) ? 1 : 0;
            // Only a request the member chose to share can go on the church's list.
            $stmt = $conn->prepare("UPDATE member_prayer_requests SET status=?, reply=?, on_wall=IF(share_with='Church',?,0), reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status<>'Withdrawn'");
            $stmt->bind_param('ssiii', $new, $reply, $wall, $uid, $id);
        } else {
            $stmt = $conn->prepare("UPDATE member_testimonies SET status=?, reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status<>'Withdrawn'");
            $stmt->bind_param('sii', $new, $uid, $id);
        }
        $stmt->execute();
        ce_flash($stmt->affected_rows > 0 ? 'success' : 'danger', $stmt->affected_rows > 0 ? 'Saved.' : 'The member has withdrawn this one.');
        $stmt->close();
    } catch (RuntimeException $e) {
        ce_flash('danger', $e->getMessage());
    }
    ce_redirect("fellowship.php?tab=$tab&status=$status");
}

$counts = $ready ? array_column(ce_query_all($conn, "SELECT status, COUNT(*) AS n FROM $table GROUP BY status"), 'n', 'status') : [];
$rows = $ready ? ce_query_all($conn, "SELECT t.*, m.full_name, m.member_no, m.phone FROM $table t JOIN members m ON m.id=t.member_id WHERE t.status='$status' ORDER BY t.id " . ($status === 'Pending' ? 'ASC' : 'DESC') . ' LIMIT 200') : [];
$pageTitle = $isRequests ? 'Prayer Requests' : 'Testimonies';
require_once '../includes/header.php';
require_once '../includes/sidebar.php';
?>
<link rel="stylesheet" href="../assets/css/church-admin.css"><link rel="stylesheet" href="../assets/css/church-manager.css"><link rel="stylesheet" href="../assets/css/member-ui.css?v=<?= (int)@filemtime(__DIR__ . '/../assets/css/member-ui.css') ?>">
<div class="main-content"><?php include '../includes/topbar.php'; ?><div class="content-area">
<?php ce_show_flash(); ?>
<div class="church-page-head"><div><h2><i class="fas <?= $isRequests ? 'fa-hands-praying' : 'fa-comment-dots' ?>"></i> <?= $pageTitle ?></h2><p><?= $isRequests ? 'What members have asked the church to pray for. Please keep these private.' : 'Read or listen to each testimony before it is shared with the church.' ?></p></div></div>
<?php mc_worship_tabs($tab); ?>
<?php if (!$ready): ?><div class="alert alert-warning"><strong>Setup required.</strong> Run <code>database/faith_growth.sql</code> first.</div><?php else: ?>
<nav class="mf-chips" aria-label="Show"><?php foreach ($statuses as $key => $name): ?><a href="?tab=<?= $tab ?>&amp;status=<?= $key ?>"<?= $key === $status ? ' class="active" aria-current="page"' : '' ?>><?= $name ?> (<?= (int)($counts[$key] ?? 0) ?>)</a><?php endforeach; ?></nav>
<?php foreach ($rows as $r): ?>
<article class="mf-post mf-narrow">
    <header><span class="mf-avatar" aria-hidden="true"><i class="fas fa-user"></i></span><div><strong><?= ce_h($r['full_name']) ?></strong><small><?= ce_h(implode(' · ', array_filter([$r['member_no'], $r['phone'], member_ago((string)$r['created_at'])]))) ?></small></div></header>
    <h3><?= ce_h($r['title']) ?></h3>
    <p class="mf-readings"><?= $isRequests ? ($r['share_with'] === 'Church' ? 'May be shared with the church' : 'For the leaders only') . ', ' : '' ?><?= (int)$r['show_name'] ? 'name shown to members' : 'name hidden from members' ?></p>
    <?php if ($r['body'] !== ''): ?><div class="mf-text"><?= nl2br(ce_h($r['body'])) ?></div><?php endif; ?>
    <?php member_voice_player($isRequests ? 'request' : 'testimony', (int)$r['id'], fw_voice_seconds($r)); ?>
    <form method="post" action="?tab=<?= $tab ?>&amp;status=<?= $status ?>" class="mf-form mf-review">
        <input type="hidden" name="csrf_token" value="<?= ce_h(ce_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <?php if ($isRequests): ?>
        <label for="reply<?= (int)$r['id'] ?>">Reply to the member (only they will see it)</label><textarea class="form-control" id="reply<?= (int)$r['id'] ?>" name="reply" rows="2" maxlength="3000"><?= ce_h($r['reply']) ?></textarea>
        <?php if ($r['share_with'] === 'Church'): ?><label class="mf-check"><input type="checkbox" name="on_wall" value="1"<?= (int)$r['on_wall'] ? ' checked' : '' ?>> <span>Show on the church's prayer list</span></label><?php endif; ?>
        <div><button class="btn btn-primary btn-sm" name="status" value="Praying">We are praying</button> <button class="btn btn-outline btn-sm" name="status" value="Answered">Answered</button></div>
        <?php else: ?><div>
            <?php if ($status !== 'Approved'): ?><button class="btn btn-primary btn-sm" name="status" value="Approved">Share with the church</button><?php endif; ?>
            <?php if ($status !== 'Declined'): ?><button class="btn btn-outline btn-sm" name="status" value="Declined">Do not share</button><?php endif; ?></div>
        <?php endif; ?>
    </form>
</article>
<?php endforeach; if (!$rows): ?><div class="mf-empty mf-narrow"><i class="fas fa-circle-check" aria-hidden="true"></i><h3>Nothing here</h3><p><?= $status === 'Pending' ? 'Everything has been read.' : 'There are none with this status.' ?></p></div><?php endif; endif; ?>
</div></div><?php require_once '../includes/footer.php'; ?>
