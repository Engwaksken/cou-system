<?php
declare(strict_types=1);

// Finds new announcements, events, programs, tips, pledges and payments, queues a notification
// for each member according to their settings, then sends queued push, email and SMS messages.
// Run every 10-15 minutes, for example:
// */10 * * * * /usr/bin/php /path/to/cron/member_notifications.php
//
// The first run only records what already exists, so members are not sent old items.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this from the command line.');
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/member-notify.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn->set_charset('utf8mb4');
// Reminder times (Saturday 8 am, Sunday 7 am, day-before from 8 am) are Uganda time, whatever the server's own zone.
date_default_timezone_set('Africa/Kampala');
$conn->query("SET time_zone = '+03:00'");

if (!mn_ready($conn)) exit("Run database/member_notifications.sql first.\n");
// The lock is shared by every database on the server, so its name includes this one.
$lock = "LEFT(CONCAT('member_notifications:', DATABASE()), 64)";
if (!(int)($conn->query("SELECT GET_LOCK($lock, 0)")->fetch_row()[0] ?? 0)) exit("Already running.\n");

$init = mn_state($conn, 'initialized') === null;
$queued = 0;

/** Sends a church-wide item, or only records it on the first run. */
$item = function (string $category, string $refKey, string $title, string $body, ?array $departments = null) use ($conn, $init, &$queued): void {
    if ($init) {
        mn_mark_sent($conn, $refKey);
    } elseif (mn_broadcast($conn, $category, $refKey, $title, $body, $departments)) {
        $queued++;
    }
};

$short = fn(?string $text, int $max = 220) => mb_strimwidth(trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string)$text, ENT_QUOTES, 'UTF-8')))), 0, $max, '…');
$when = function (?string $date, ?string $time = null, ?string $venue = null): string {
    $text = $date ? date('D j M Y', strtotime($date)) : '';
    if ($time) $text .= ' at ' . date('g:i a', strtotime($time));
    if ($venue) $text .= ', ' . trim($venue);
    return $text;
};

/* ------------------------------------------------------------------ church-wide items */

if (mn_has_table($conn, 'church_announcements')) {
    $rows = mn_rows($conn, "SELECT id, title, message, priority FROM church_announcements
        WHERE status='Published' AND (publish_from IS NULL OR publish_from<=NOW()) AND (publish_until IS NULL OR publish_until>=NOW())");
    foreach ($rows as $a) {
        $title = ($a['priority'] === 'Urgent' ? 'Urgent: ' : '') . $a['title'];
        $item('announcements', 'announcement:' . $a['id'], $title, $short($a['message']), announcement_department_names($conn, (int)$a['id']));
    }
}

if (mn_has_table($conn, 'events')) {
    foreach (mn_rows($conn, 'SELECT id, title, event_date, event_time, venue FROM events WHERE event_date>=CURDATE()') as $e) {
        $item('events', 'event:' . $e['id'], 'New event: ' . $e['title'], $when($e['event_date'], $e['event_time'], $e['venue']));
    }
}

// Programs for chosen departments are not announced to everyone.
$forEveryone = mn_has_table($conn, 'church_program_departments') ? ' AND NOT EXISTS (SELECT 1 FROM church_program_departments d WHERE d.program_id=church_programs.id)' : '';
if (mn_has_table($conn, 'church_programs')) {
    $rows = mn_rows($conn, "SELECT id, title, program_date, start_time, venue FROM church_programs
        WHERE program_date>=CURDATE() AND COALESCE(status,'Scheduled') NOT IN ('Draft','Cancelled')$forEveryone");
    foreach ($rows as $p) {
        $item('programs', 'program:' . $p['id'], 'Upcoming: ' . $p['title'], $when($p['program_date'], $p['start_time'], $p['venue']));
    }
}

if (mn_has_table($conn, 'department_tips')) {
    foreach (mn_rows($conn, "SELECT id, department, title, content FROM department_tips WHERE status='Published'") as $t) {
        $label = $t['department'] === 'education' ? 'Education tip' : 'Health tip';
        $item('tips', 'tip:' . $t['id'], "$label: {$t['title']}", $short($t['content']));
    }
}

// Service summaries (lessons from the last two weeks' services), once they are published.
if (mn_has_table($conn, 'church_services') && mn_has_column($conn, 'church_services', 'lessons_learnt')) {
    $byAudience = mn_has_column($conn, 'church_services', 'audience') ? " AND audience<>'Selected Departments'" : '';
    $rows = mn_rows($conn, "SELECT id, service_title, theme, lessons_learnt FROM church_services
        WHERE status NOT IN ('Draft','Cancelled','Upcoming') AND service_date BETWEEN CURDATE() - INTERVAL 14 DAY AND CURDATE()
        AND TRIM(COALESCE(lessons_learnt,''))<>''$byAudience");
    foreach ($rows as $s) {
        $item('word', 'service_summary:' . $s['id'], 'Service summary: ' . (trim((string)$s['theme']) ?: $s['service_title']), $short($s['lessons_learnt']));
    }
}

// The Word for today, each morning from 6 am at the church.
require_once __DIR__ . '/../includes/access.php';
if (!$init && (int)church_now()->format('G') >= 6) {
    require_once __DIR__ . '/../includes/member-content-functions.php';
    $word = mc_daily_word($conn);
    $item('word', 'daily_word:' . church_now()->format('Y-m-d'), 'Word for today: ' . $word['reference'],
        $short($word['verse_text'], 400) . ($word['reflection'] !== '' ? "\n\n" . $short($word['reflection'], 300) : ''));
}

// Today's devotional, with the Word for today.
if (!$init && (int)church_now()->format('G') >= 6) {
    require_once __DIR__ . '/../includes/fellowship-functions.php';
    $devotional = fw_today_devotional($conn, 0);
    if ($devotional) $item('word', 'devotional:' . $devotional['id'], 'Today\'s devotional: ' . $devotional['title'], $short($devotional['body'], 300));
}

// Prayer time, to members who are signed in to the app. Skipped once they have answered the popup, during a snooze, or when more than
// half an hour late. Not listed under Notifications in the app, so it is removed after a week.
require_once __DIR__ . '/../includes/prayer-reminders.php';
if (!$init && pr_ready($conn)) {
    require_once __DIR__ . '/../includes/member-content-functions.php';
    $prayer = mc_prayer_now($conn);
    $withPhone = array_map(fn($r) => (int)$r['member_id'], mn_rows($conn, 'SELECT DISTINCT member_id FROM member_push_devices'));
    foreach (array_intersect($withPhone, mn_recipients($conn)) as $memberId) {
        $settings = pr_settings($conn, $memberId);
        $current = pr_current_slot($settings, church_now());
        if (!$current || $current['minutes'] >= 30 || !pr_due($settings, church_now())['due']) continue;
        mn_enqueue($conn, $memberId, 'prayer', 'prayer:' . $current['slot'], 'It is time to pray', $prayer['title'], ['push']);
        $queued++;
    }
    mn_exec($conn, "DELETE FROM member_notifications WHERE category='prayer' AND created_at < NOW() - INTERVAL 7 DAY");
}

// Day-before reminders, sent from 8 am. Not recorded on the first run, so tomorrow's still go out.
if (!$init && (int)date('G') >= 8) {
    if (mn_has_table($conn, 'church_programs')) {
        $rows = mn_rows($conn, "SELECT id, title, program_date, start_time, venue FROM church_programs
            WHERE program_date=CURDATE() + INTERVAL 1 DAY AND COALESCE(status,'Scheduled') NOT IN ('Draft','Cancelled')$forEveryone");
        foreach ($rows as $p) {
            $item('reminders', 'program_reminder:' . $p['id'], 'Tomorrow: ' . $p['title'], $when($p['program_date'], $p['start_time'], $p['venue']));
        }
    }
    if (mn_has_table($conn, 'events')) {
        foreach (mn_rows($conn, 'SELECT id, title, event_date, event_time, venue FROM events WHERE event_date=CURDATE() + INTERVAL 1 DAY') as $e) {
            $item('reminders', 'event_reminder:' . $e['id'], 'Tomorrow: ' . $e['title'], $when($e['event_date'], $e['event_time'], $e['venue']));
        }
    }
}

/* ------------------------------------------------------------------ a member's own pledges and payments */

/** Rows added since the last run (by id). On the first run, only records where to start. */
$newRows = function (string $table, string $sql) use ($conn, $init): array {
    if (!mn_has_table($conn, $table)) return [];
    $max = (int)($conn->query("SELECT COALESCE(MAX(id),0) FROM `$table`")->fetch_row()[0] ?? 0);
    $last = (int)(mn_state($conn, "last_id:$table") ?? $max);
    mn_set_state($conn, "last_id:$table", (string)$max);
    return $init || $max <= $last ? [] : mn_rows($conn, $sql, 'ii', [$last, $max]);
};
$ugx = fn($amount) => 'UGX ' . number_format((float)$amount);

foreach ($newRows('pledges', 'SELECT id, member_id, pledge_no, amount_pledged, pledge_reason, due_date FROM pledges WHERE id>? AND id<=? AND member_id IS NOT NULL') as $p) {
    $body = "Your pledge {$p['pledge_no']} of {$ugx($p['amount_pledged'])}" . ($p['pledge_reason'] ? " for {$p['pledge_reason']}" : '') . ' has been recorded'
        . ($p['due_date'] ? ', due ' . date('j M Y', strtotime($p['due_date'])) : '') . '. Thank you.';
    mn_enqueue($conn, (int)$p['member_id'], 'pledges', 'pledge:' . $p['id'], 'Pledge recorded', $body);
    $queued++;
}

$pledgePayments = $newRows('pledge_payments', 'SELECT pp.id, pp.amount, pp.receipt_no, p.id AS pledge_id, p.member_id, p.pledge_no, p.status, p.amount_pledged, p.amount_paid
    FROM pledge_payments pp JOIN pledges p ON p.id=pp.pledge_id WHERE pp.id>? AND pp.id<=? AND p.member_id IS NOT NULL');
foreach ($pledgePayments as $pay) {
    $memberId = (int)$pay['member_id'];
    $balance = max(0, (float)$pay['amount_pledged'] - (float)$pay['amount_paid']);
    // The pledge module emails its own receipt, so this one goes by push and SMS only.
    mn_enqueue($conn, $memberId, 'payments', 'pledge_payment:' . $pay['id'], 'Pledge payment received',
        "We received {$ugx($pay['amount'])} for pledge {$pay['pledge_no']} (receipt {$pay['receipt_no']}). Balance: {$ugx($balance)}. God bless you.", ['push', 'sms']);
    if ($pay['status'] === 'Fulfilled') {
        mn_enqueue($conn, $memberId, 'pledges', 'pledge_fulfilled:' . $pay['pledge_id'], 'Pledge fully paid',
            "Your pledge {$pay['pledge_no']} of {$ugx($pay['amount_pledged'])} is now fully paid. Thank you for your faithful giving.");
    }
    $queued++;
}

// Tithe, thanksgiving, offertory and Good Samaritan giving is not shown to members, so it is not notified here.
$givingTypes = [
    'contributions' => ['Contribution', 'contributed_on'],
];
foreach ($givingTypes as $table => [$label, $dateCol]) {
    foreach ($newRows($table, "SELECT id, member_id, amount, receipt_no, `$dateCol` AS paid_on FROM `$table` WHERE id>? AND id<=? AND member_id IS NOT NULL") as $g) {
        mn_enqueue($conn, (int)$g['member_id'], 'payments', "$table:{$g['id']}", "$label received",
            "We received your " . strtolower($label) . " of {$ugx($g['amount'])} on " . date('j M Y', strtotime($g['paid_on'])) . " (receipt {$g['receipt_no']}). God bless you.");
        $queued++;
    }
}

/* ------------------------------------------------------------------ weekend pledge reminders */

// Saturday from 8 am: a reminder by the member's chosen channels. Sunday from 7 am: a short push before service.
// One message per member for all their unpaid pledges. Skipped if the job was not running that morning.
$weekday = (int)date('N');
$hour = (int)date('G');
$weekend = match (true) {
    $weekday === 6 && $hour >= 8 && $hour < 12 => 'saturday',
    $weekday === 7 && $hour >= 7 && $hour < 10 => 'sunday',
    default => null,
};
if (!$init && $weekend && mn_has_table($conn, 'pledges') && mn_state($conn, 'pledge_reminders:' . date('Y-m-d')) === null) {
    require_once __DIR__ . '/../includes/pledge-types.php';
    [$typeSelect, $typeJoin] = pledge_purpose_sql($conn);
    $projectJoin = mn_has_table($conn, 'projects') ? 'LEFT JOIN projects pr ON pr.id=p.project_id' : '';
    $projectName = $projectJoin ? 'pr.name' : 'NULL';
    $rows = mn_rows($conn, "SELECT p.member_id, p.pledge_no, p.pledge_reason, p.amount_pledged, p.amount_paid, $projectName AS project_name $typeSelect
        FROM pledges p $projectJoin $typeJoin
        WHERE p.member_id IS NOT NULL AND p.status IN ('Pending','Partial') AND p.amount_pledged - p.amount_paid > 0
        ORDER BY p.member_id, p.pledge_date, p.id");
    $byMember = [];
    foreach ($rows as $r) $byMember[(int)$r['member_id']][] = $r;

    foreach ($byMember as $memberId => $pledges) {
        $balance = array_sum(array_map(fn($p) => (float)$p['amount_pledged'] - (float)$p['amount_paid'], $pledges));
        $refKey = "pledge_reminder:$weekend:$memberId:" . date('Y-m-d');
        if ($weekend === 'sunday') {
            mn_enqueue($conn, $memberId, 'reminders', $refKey, 'Bring your pledge today',
                "Your pledge balance is {$ugx($balance)}. You can make a payment at church today. Thank you.", ['push']);
        } else {
            $p = $pledges[0];
            $body = count($pledges) === 1
                ? "Your pledge {$p['pledge_no']} (" . pledge_purpose($p) . ") has a balance of {$ugx($balance)}."
                : 'You have ' . count($pledges) . " unpaid pledges with a total balance of {$ugx($balance)}: "
                    . implode('; ', array_map(fn($p) => pledge_purpose($p) . ' ' . $ugx((float)$p['amount_pledged'] - (float)$p['amount_paid']), $pledges)) . '.';
            mn_enqueue($conn, $memberId, 'reminders', $refKey, 'Pledge reminder', "$body Thank you for your faithful giving.");
        }
        $queued++;
    }
    mn_set_state($conn, 'pledge_reminders:' . date('Y-m-d'), (string)count($byMember));
}

if ($init) {
    mn_set_state($conn, 'initialized', date('Y-m-d H:i:s'));
    echo "First run: recorded existing items; new items will be sent from now on.\n";
}

$sent = mn_deliver($conn);
mn_set_state($conn, 'last_run', (string)time()); // shown in Settings, Push
echo date('Y-m-d H:i:s') . " queued $queued item(s); sent push {$sent['push']}, email {$sent['email']}, SMS {$sent['sms']}.\n";
$conn->query("SELECT RELEASE_LOCK($lock)");

/** Department names an announcement is limited to, or null when it is for all members. */
function announcement_department_names(mysqli $conn, int $announcementId): ?array
{
    if (!mn_has_table($conn, 'church_announcement_departments') || !mn_has_table($conn, 'departments')) return null;
    $ids = array_map(fn($r) => (int)$r['department_id'], mn_rows($conn, 'SELECT department_id FROM church_announcement_departments WHERE announcement_id=?', 'i', [$announcementId]));
    if (!$ids) return null;
    $idCol = mn_has_column($conn, 'departments', 'id') ? 'id' : 'department_id';
    foreach (['department_name', 'name', 'title'] as $nameCol) {
        if (!mn_has_column($conn, 'departments', $nameCol)) continue;
        $rows = mn_rows($conn, "SELECT `$nameCol` AS name FROM departments WHERE `$idCol` IN (" . implode(',', $ids) . ')');
        return array_values(array_filter(array_map(fn($r) => trim((string)$r['name']), $rows)));
    }
    return [];
}
