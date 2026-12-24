<?php
declare(strict_types=1);
$pageTitle = 'Notification Settings';
require_once __DIR__ . '/../config/config.php';
requireLogin();
require_once __DIR__ . '/../includes/member-content-functions.php';
require_once __DIR__ . '/../includes/member-feed.php';
require_once __DIR__ . '/../includes/member-notify.php';
require_once __DIR__ . '/../includes/prayer-reminders.php';
require_permission('member.profile.view');

$memberId = current_member_id();
$hasPrayer = $memberId > 0 && pr_ready($conn);
$hasChannels = $memberId > 0 && mn_ready($conn);
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $memberId > 0) {
    if (!member_csrf_ok()) $error = 'This page has been open for a long time. Please try again.';
    if (!$error && $hasPrayer) $error = pr_save($conn, $memberId, $_POST['popup'] ?? 0, $_POST['times'] ?? [], $_POST['days'] ?? []);
    if (!$error) {
        if ($hasChannels && is_array($_POST['settings'] ?? null)) mn_save_prefs($conn, $memberId, $_POST['settings']);
        $_SESSION['member_saved'] = 'Your notification settings were saved.';
        redirect(BASE_URL . 'member/notifications.php');
    }
}
$saved = $_SESSION['member_saved'] ?? null;
unset($_SESSION['member_saved']);

require_once __DIR__ . '/../includes/header.php';
$prayer = $hasPrayer ? pr_settings($conn, $memberId) : null;
if ($error && $hasPrayer) {
    // Keep what the member typed.
    $prayer['popup'] = !empty($_POST['popup']);
    $prayer['times'] = array_slice(array_filter((array)($_POST['times'] ?? []), 'is_string'), 0, PR_MAX_TIMES);
    $prayer['days'] = array_map('intval', array_filter((array)($_POST['days'] ?? []), 'is_scalar'));
}
$prefs = $hasChannels ? mn_prefs($conn, $memberId) : [];
$channels = $hasChannels ? mn_channels($conn, $memberId) : [];
$channelLabels = ['push' => 'Phone app', 'email' => 'Email', 'sms' => 'SMS'];
/** One on/off switch. A switch that cannot be used keeps its saved value. */
$switch = static function (string $category, string $channel) use ($prefs, $channels, $channelLabels): void {
    $on = $prefs[$category][$channel];
    $usable = $channels[$channel]['available'] || $on;
    $name = "settings[$category][$channel]";
    ?><label class="nt-switch<?= $usable ? '' : ' off' ?>"><input type="checkbox" name="<?= mf_e($name) ?>" value="1"<?= $on ? ' checked' : '' ?><?= $usable ? '' : ' disabled' ?>><i aria-hidden="true"></i><span><?= $channelLabels[$channel] ?></span></label><?php
};
include __DIR__ . '/../includes/sidebar.php';
?>
<div class="main-content"><?php include __DIR__ . '/../includes/topbar.php'; ?><div class="content-area">
<div class="mh-greet"><div><h2>Notification Settings</h2><p>Choose when to be reminded to pray, and what the church may send you.</p></div></div>
<?php if ($saved): ?><div class="alert alert-success" role="status"><?= mf_e($saved) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= mf_e($error) ?></div><?php endif; ?>
<?php if (!$hasPrayer && !$hasChannels): ?>
<div class="mf-empty"><i class="fas fa-bell" aria-hidden="true"></i><h3>Not available yet</h3><p><?= $memberId > 0 ? 'The church has not switched on notifications yet.' : 'These settings are for church members. Your login is not linked to a member record.' ?></p></div>
<?php else: ?>
<form method="post" class="nt-form">
    <input type="hidden" name="csrf_token" value="<?= mf_e(member_csrf()) ?>">
    <?php if ($hasPrayer): ?>
    <section class="mh-panel">
        <h3><i class="fas fa-hands-praying" aria-hidden="true"></i> Prayer time</h3>
        <label class="nt-switch wide"><input type="checkbox" name="popup" value="1"<?= $prayer['popup'] ? ' checked' : '' ?>><i aria-hidden="true"></i><span>Show a popup when it is time to pray<small>On the website and in the app, while they are open</small></span></label>
        <?php if ($hasChannels): ?>
        <input type="hidden" name="settings[prayer][set]" value="1">
        <label class="nt-switch wide"><input type="checkbox" name="settings[prayer][push]" value="1"<?= $prefs['prayer']['push'] ? ' checked' : '' ?>><i aria-hidden="true"></i><span>Send a notification to my phone<small><?= $channels['push']['available'] ? 'Works when the app is closed. You need to be signed in to the app.' : mf_e($channels['push']['note']) ?></small></span></label>
        <?php endif; ?>
        <div class="nt-field"><strong>My prayer times</strong>
            <div class="nt-times" data-times data-max="<?= PR_MAX_TIMES ?>">
                <?php foreach ($prayer['times'] ?: [''] as $time): ?><span class="nt-time"><input type="time" name="times[]" value="<?= mf_e($time) ?>" aria-label="Prayer time"><button type="button" data-remove-time aria-label="Remove this time"><i class="fas fa-xmark" aria-hidden="true"></i></button></span><?php endforeach; ?>
                <button type="button" class="nt-add" data-add-time><i class="fas fa-plus" aria-hidden="true"></i> Add a time</button>
            </div>
        </div>
        <fieldset class="nt-field"><legend>On these days</legend><div class="nt-days"><?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $d => $label): ?><label><input type="checkbox" name="days[]" value="<?= $d ?>"<?= in_array($d, $prayer['days'], true) ? ' checked' : '' ?>><span><?= $label ?></span></label><?php endforeach; ?></div></fieldset>
        <p class="nt-browser" data-browser-alerts hidden><button type="button" class="btn btn-outline-primary"><i class="fas fa-bell" aria-hidden="true"></i> Allow alerts in this browser</button> <span>So you notice the reminder when you are looking at another tab. The website must stay open.</span></p>
    </section>
    <?php endif; ?>
    <?php if ($hasChannels): ?>
    <section class="mh-panel">
        <h3><i class="fas fa-bell" aria-hidden="true"></i> Church messages</h3>
        <ul class="nt-channels"><?php foreach ($channelLabels as $channel => $label): if (!$channels[$channel]['note']) continue; ?><li><strong><?= $label ?>:</strong> <?= mf_e($channels[$channel]['note']) ?></li><?php endforeach; ?></ul>
        <?php foreach (mn_categories() as $key => $c): if ($key === 'prayer') continue; ?>
        <div class="nt-row" role="group" aria-label="<?= mf_e($c['label']) ?>">
            <div><strong><?= mf_e($c['label']) ?></strong><small><?= mf_e($c['description']) ?></small></div>
            <div class="nt-switches"><input type="hidden" name="settings[<?= mf_e($key) ?>][set]" value="1"><?php foreach (MN_CHANNELS as $channel) $switch($key, $channel); ?></div>
        </div>
        <?php endforeach; ?>
        <p class="nt-note">SMS messages are paid for by the church, so please keep them for what matters most to you.</p>
    </section>
    <?php endif; ?>
    <button type="submit" class="btn btn-primary nt-save"><i class="fas fa-check" aria-hidden="true"></i> Save my settings</button>
</form>
<?php endif; ?>
</div></div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
