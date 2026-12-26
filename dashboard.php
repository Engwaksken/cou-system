<?php
$pageTitle = 'Dashboard';
require_once 'config/config.php';
requireLogin();

$isMember = function_exists('is_member_user') && is_member_user();

if ($isMember) {
    $memberId = current_member_id();
    $member = null;

    if ($memberId > 0) {
        $stmt = $conn->prepare("SELECT m.* FROM members m WHERE m.id=? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('i', $memberId);
            $stmt->execute();
            $member = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
        }
    }

    require_once 'includes/member-content-functions.php';
    $word = mc_daily_word($conn);
    require_once 'includes/member-word-card.php';
    $latestService = mc_service_summaries($conn, $memberId, 1)[0] ?? null;
    $comingUp = mc_coming_up($conn, 4, $memberId);
    require_once 'includes/fellowship-functions.php';
    $devotional = fw_today_devotional($conn, $memberId);
    $notices = [];
    if (access_table_exists($conn, 'church_announcements')) {
        $result = $conn->query("SELECT title, message, COALESCE(publish_from, created_at) AS posted_on FROM church_announcements WHERE status='Published' AND (publish_from IS NULL OR publish_from<=NOW()) AND (publish_until IS NULL OR publish_until>=NOW())" . mc_audience_sql($conn, 'church_announcement_departments', 'announcement_id', 'church_announcements.id', $memberId) . " ORDER BY FIELD(priority,'Urgent','Important','Normal'), publish_from DESC, id DESC LIMIT 3");
        while ($result && $row = $result->fetch_assoc()) $notices[] = $row;
    }
    $reading = mc_word_reading($conn, $memberId);
    $prayerNow = mc_prayer_now($conn);
    $summaryAmen = $latestService ? (mc_amens($conn, $memberId, 'summary', [(string)$latestService['id']])[(string)$latestService['id']] ?? null) : null;
    // Circles at the top of the page; a gold ring means there is something new, or a program today or tomorrow.
    $weekAgo = church_now()->modify('-7 days')->format('Y-m-d');
    $stories = [
        ['member/daily-word.php', 'fa-book-bible', 'Word', !($reading['read_today'] ?? false)],
        ['member/prayers.php', 'fa-hands-praying', 'Pray', false],
        ['member/service-summary.php', 'fa-church', 'Sunday', $latestService && $latestService['service_date'] >= $weekAgo],
        ['member/grow.php', 'fa-seedling', 'Grow', $devotional && !($devotional['amen']['mine'] ?? false)],
        ['member/testimonies.php', 'fa-comment-dots', 'Testimonies', false],
        ['member/programs.php', 'fa-calendar-days', 'Programs', $comingUp && (string)$comingUp[0]['date'] <= church_now()->modify('+1 day')->format('Y-m-d')],
        ['member/announcements.php', 'fa-bullhorn', 'News', $notices && (string)$notices[0]['posted_on'] >= $weekAgo],
        ['member/notebook.php', 'fa-pen', 'Notes', false],
    ];
    $hour = (int)church_now()->format('G');
    $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
    $memberFirstName = explode(' ', trim((string)($member['full_name'] ?? ($_SESSION['full_name'] ?? 'Member'))))[0];

    include 'includes/header.php';
    include 'includes/sidebar.php';
    ?>
    <div class="main-content">
        <?php include 'includes/topbar.php'; ?>
        <div class="content-area member-dashboard">
            <?= showFlash(); ?>
            <div class="mh-greet">
                <div><h2><?= h($greeting . ', ' . $memberFirstName) ?></h2><p><?= church_now()->format('l, j F Y') ?></p></div>
                <span class="mh-no">Member No. <?= h((string)($member['member_no'] ?? '-')) ?></span>
            </div>

            <nav class="mf-stories" aria-label="Today">
                <?php foreach ($stories as [$page, $icon, $label, $isNew]): ?><a href="<?= h(BASE_URL . $page) ?>"<?= $isNew ? ' class="new"' : '' ?>><span><i class="fas <?= h($icon) ?>" aria-hidden="true"></i></span><?= h($label) ?></a><?php endforeach; ?>
            </nav>

            <?php member_word_card($word, $reading, mc_word_amen($conn, $memberId)); ?>

            <div class="mh-columns">
                <div>
                    <?php if ($devotional) member_faith_post($devotional); ?>
                    <?php if ($latestService): member_service_post($latestService, $summaryAmen); else: ?>
                    <div class="mf-empty"><i class="fas fa-church" aria-hidden="true"></i><h3>From our last service</h3><p>The message will appear here once it is published.</p></div>
                    <?php endif; ?>
                    <?php foreach ($notices as $notice): ?>
                    <article class="mf-post">
                        <header><span class="mf-avatar" aria-hidden="true"><i class="fas fa-bullhorn"></i></span><div><strong>Church news</strong><small><?= h(member_ago((string)$notice['posted_on'])) ?></small></div></header>
                        <h3><?= h((string)$notice['title']) ?></h3>
                        <div class="mf-text" data-clamp><?= nl2br(h(trim(strip_tags((string)$notice['message'])))) ?></div>
                        <footer><?php member_share_button($notice['title'] . "\n" . trim(strip_tags((string)$notice['message']))); ?><a class="mf-action" href="<?= h(BASE_URL . 'member/announcements.php') ?>"><i class="fas fa-newspaper" aria-hidden="true"></i> <span>All news</span></a></footer>
                    </article>
                    <?php endforeach; ?>
                </div>
                <div>
                    <section class="mh-panel mh-pray">
                        <span><?= h($prayerNow['category']) ?></span>
                        <h3><?= h($prayerNow['title']) ?></h3>
                        <p><?= h(mb_strimwidth(preg_replace('/\s+/', ' ', $prayerNow['text']), 0, 120, '…')) ?></p>
                        <a class="mp-start" href="<?= h(BASE_URL . 'member/prayers.php') ?>"><i class="fas fa-hands-praying" aria-hidden="true"></i> Pray now</a>
                        <a class="mh-times" href="<?= h(BASE_URL . 'member/notifications.php') ?>"><i class="fas fa-bell" aria-hidden="true"></i> My prayer times</a>
                        <a class="mh-times" href="<?= h(BASE_URL . 'member/prayer-requests.php') ?>"><i class="fas fa-envelope-open-text" aria-hidden="true"></i> Ask for prayer</a>
                    </section>
                    <section class="mh-panel">
                        <div class="mh-panel-head"><h3>Coming up</h3><a href="<?= h(BASE_URL . 'member/programs.php') ?>">All programs</a></div>
                        <?php if ($comingUp): ?><ul class="mh-list"><?php foreach ($comingUp as $item): ?>
                            <li><div class="mh-date"><b><?= date('j', strtotime($item['date'])) ?></b><span><?= date('M', strtotime($item['date'])) ?></span></div>
                                <div><strong><?= h((string)$item['title']) ?></strong><small><?= h(implode(' · ', array_filter([date('l', strtotime($item['date'])), $item['time'] ? date('g:i a', strtotime($item['time'])) : '', (string)$item['venue']]))) ?></small></div></li>
                        <?php endforeach; ?></ul><?php else: ?><p class="mh-empty">Nothing is planned yet.</p><?php endif; ?>
                    </section>
                    <?php require_once 'includes/app-links.php'; if ($appLinks = app_store_links($conn)): ?>
                    <section class="mh-panel">
                        <div class="mh-panel-head"><h3>Get the church app</h3></div>
                        <?php app_store_buttons($appLinks); ?>
                    </section>
                    <?php endif; ?>
                </div>
            </div>

        </div>
    </div>
    <?php require_once 'includes/footer.php';
    exit;
}

$total_members   = numRows("SELECT id FROM members WHERE status='Active'");
$total_youth     = numRows("SELECT id FROM youth WHERE status='Active'");
$total_baptisms  = numRows("SELECT id FROM baptisms");
$total_ss        = numRows("SELECT id FROM sunday_school_pupils WHERE status='Active'");
$fu_count        = numRows("SELECT id FROM fathers_union WHERE status='Active'");
$mu_count        = numRows("SELECT id FROM mothers_union WHERE status='Active'");
$recent_members = mysqli_query($conn,"SELECT * FROM members ORDER BY created_at DESC LIMIT 6");
require_once 'includes/member-content-functions.php';
$dailyVerse = mc_dashboard_verses($conn, 1)[0] ?? null;
include 'includes/header.php';
include 'includes/sidebar.php';
?>
<div class="main-content"><?php include 'includes/topbar.php'; ?><div class="content-area"><?= showFlash(); ?>
<div style="background:linear-gradient(135deg,#4a1e8f,#7b3fcf);border-radius:12px;color:#fff;padding:18px 24px;margin-bottom:24px;display:flex;justify-content:space-between;align-items:center;"><div><h4 style="margin:0;font-weight:700;">Welcome back, <?= h(explode(' ', $_SESSION['full_name'] ?? 'Admin')[0]) ?></h4><small><?= date('l, d F Y') ?></small><?php if ($dailyVerse): ?><blockquote style="margin:10px 0 0;padding-left:12px;border-left:3px solid rgba(255,255,255,.5);font-style:italic;white-space:pre-wrap;max-width:720px;"><?= h((string)$dailyVerse['verse_text']) ?><footer style="margin-top:4px;font-style:normal;font-weight:700;font-size:13px;"><?= h((string)$dailyVerse['reference']) ?> <span style="font-weight:400;opacity:.8;">(<?= h((string)$dailyVerse['translation']) ?>)</span></footer></blockquote><?php endif; ?></div><i class="fas fa-church" style="font-size:42px;opacity:.25;"></i></div>
<div class="dashboard-stat-grid">
<?php foreach ([[$total_members,'Members','fa-users','#4a1e8f'],[$total_youth,'Youth','fa-user-friends','#6f42c1'],[$total_baptisms,'Baptisms','fa-water','#007bff'],[$total_ss,'Pupils','fa-child','#17a2b8'],[$fu_count,'Fathers','fa-male','#20c997'],[$mu_count,'Mothers','fa-female','#e83e8c']] as $stat): ?>
<div class="stat-card"><div class="stat-icon"><i class="fas <?= h($stat[2]) ?>"></i></div><div><div class="stat-number"><?= (int)$stat[0] ?></div><div class="stat-label"><?= h($stat[1]) ?></div></div></div>
<?php endforeach; ?></div>
<div class="card"><div class="card-header d-flex justify-content-between align-items-center"><span><i class="fas fa-users"></i> Recent Members</span><a href="<?= BASE_URL ?>members/index.php" class="btn btn-sm btn-primary"><i class="fas fa-user-plus"></i> Add</a></div><div class="card-body p-0"><table class="table table-sm mb-0"><tbody><?php while($m=mysqli_fetch_assoc($recent_members)): ?><tr><td style="width:50px"><span class="avatar-sm"><?= h(strtoupper(substr(trim((string)$m['full_name']),0,1))) ?></span></td><td><strong><?= h((string)$m['full_name']) ?></strong><br><small class="text-muted"><?= h((string)$m['member_no']) ?></small></td><td><small class="text-muted"><?= h((string)($m['department']??'')) ?></small></td></tr><?php endwhile; ?></tbody></table></div><div class="card-footer"><a href="<?= BASE_URL ?>members/">View all members <i class="fas fa-arrow-right"></i></a></div></div>
<div class="card mt-3"><div class="card-header"><i class="fas fa-bolt"></i> Quick Actions</div><div class="card-body"><div class="row"><?php foreach ([['members/index.php','fa-user-plus','Add Member','#4a1e8f'],['baptism/index.php','fa-water','Baptism','#007bff'],['sunday_school/index.php','fa-child','Enrol Pupil','#17a2b8'],['attendance/index.php','fa-clipboard-check','Attendance','#d4a017']] as $q): ?><div class="col-md-3 col-6 mb-2"><a href="<?= BASE_URL.h($q[0]) ?>" class="btn btn-block text-white" style="background:<?= h($q[3]) ?>"><i class="fas <?= h($q[1]) ?>"></i> <?= h($q[2]) ?></a></div><?php endforeach; ?></div></div></div>
</div></div><?php require_once 'includes/footer.php'; ?>
