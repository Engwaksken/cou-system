<?php
declare(strict_types=1);

/**
 * Daily prayer time reminders. Members choose their times and days; the website popup, the app and the phone
 * notification (cron/member_notifications.php) all use them. Table: database/prayer_reminders.sql.
 * A "slot" is one prayer time on one day, e.g. "2026-12-24 06:30", in church time.
 */

const PR_MAX_TIMES = 5;
const PR_WINDOW_MINUTES = 60;  // how long after the time the popup still appears
const PR_SNOOZE_MINUTES = 10;
const PR_DEFAULTS = ['popup' => 1, 'times' => '06:30,20:00', 'days' => '0,1,2,3,4,5,6', 'last_slot' => null, 'snooze_until' => null];

function pr_ready(mysqli $conn): bool
{
    return access_table_exists($conn, 'member_prayer_reminders');
}

/** ['popup' => bool, 'times' => ['06:30', ...], 'days' => [0 (Sunday) to 6], 'last_slot', 'snooze_until'] */
function pr_settings(mysqli $conn, int $memberId): array
{
    $stmt = $conn->prepare('SELECT popup, times, days, last_slot, snooze_until FROM member_prayer_reminders WHERE member_id=?');
    $stmt->bind_param('i', $memberId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: PR_DEFAULTS;
    $stmt->close();
    return [
        'popup' => (bool)$row['popup'],
        'times' => $row['times'] === '' ? [] : explode(',', $row['times']),
        'days' => $row['days'] === '' ? [] : array_map('intval', explode(',', $row['days'])),
        'last_slot' => $row['last_slot'],
        'snooze_until' => $row['snooze_until'],
    ];
}

/** Saves the member's choices; returns what is wrong with them, or null when saved. */
function pr_save(mysqli $conn, int $memberId, mixed $popup, mixed $times, mixed $days): ?string
{
    if (!is_array($times) || !is_array($days)) return 'Choose your prayer times and days.';
    $times = array_values(array_unique(array_filter(array_map(static fn($t) => is_string($t) ? substr(trim($t), 0, 5) : '?', $times), static fn($t) => $t !== '')));
    foreach ($times as $time) if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) return 'Enter each prayer time as hours and minutes.';
    if (count($times) > PR_MAX_TIMES) return 'Choose up to ' . PR_MAX_TIMES . ' prayer times.';
    $popup = filter_var($popup, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    if ($popup && !$times) return 'Add at least one prayer time, or turn the popup off.';
    $days = array_values(array_unique(array_map(static fn($d) => is_numeric($d) ? (int)$d : -1, $days)));
    if ($days && (min($days) < 0 || max($days) > 6)) return 'Choose days of the week.';
    if ($popup && !$days) return 'Choose at least one day, or turn the popup off.';
    sort($times);
    sort($days);
    $timeList = implode(',', $times);
    $dayList = implode(',', $days);
    $stmt = $conn->prepare('INSERT INTO member_prayer_reminders(member_id,popup,times,days) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE popup=VALUES(popup),times=VALUES(times),days=VALUES(days),snooze_until=NULL');
    $stmt->bind_param('iiss', $memberId, $popup, $timeList, $dayList);
    $stmt->execute();
    $stmt->close();
    return null;
}

/** The latest prayer time today that has passed, and how many minutes ago; null when there is none. */
function pr_current_slot(array $settings, DateTimeImmutable $now): ?array
{
    if (!in_array((int)$now->format('w'), $settings['days'], true)) return null;
    foreach (array_reverse($settings['times']) as $time) {
        if ($time > $now->format('H:i')) continue;
        $slot = $now->format('Y-m-d ') . $time;
        return ['slot' => $slot, 'minutes' => intdiv($now->getTimestamp() - (new DateTimeImmutable($slot, $now->getTimezone()))->getTimestamp(), 60)];
    }
    return null;
}

/** ['due' => is it time to pray and not yet answered, 'slot', 'next_in' => seconds until the next reminder, or null]. */
function pr_due(array $settings, DateTimeImmutable $now): array
{
    $due = false;
    $waits = [];
    $current = pr_current_slot($settings, $now);
    if ($current && $current['slot'] !== $settings['last_slot']) {
        $since = $current['minutes'];
        // A snooze counts only for the prayer time it was chosen at.
        if ($settings['snooze_until'] && $settings['snooze_until'] >= $current['slot']) {
            $snooze = new DateTimeImmutable($settings['snooze_until'], $now->getTimezone());
            $since = intdiv($now->getTimestamp() - $snooze->getTimestamp(), 60);
            if ($snooze > $now) {
                $since = -1;
                $waits[] = $snooze->getTimestamp() - $now->getTimestamp();
            }
        }
        $due = $since >= 0 && $since < PR_WINDOW_MINUTES;
    }
    for ($i = 0; $i <= 7 && $settings['days'] && $settings['times']; $i++) {
        $day = $now->modify("+$i days");
        if (!in_array((int)$day->format('w'), $settings['days'], true)) continue;
        foreach ($settings['times'] as $time) {
            $wait = (new DateTimeImmutable($day->format('Y-m-d ') . $time, $now->getTimezone()))->getTimestamp() - $now->getTimestamp();
            if ($wait > 0) { $waits[] = $wait; break 2; }
        }
    }
    return ['due' => $due, 'slot' => $due ? $current['slot'] : null, 'next_in' => $waits ? min($waits) : null];
}

/** What the website popup and the app need now; null when the member has no popup. */
function pr_status(mysqli $conn, int $memberId): ?array
{
    if ($memberId <= 0 || !pr_ready($conn)) return null;
    $settings = pr_settings($conn, $memberId);
    if (!$settings['popup']) return null;
    return pr_due($settings, church_now()) + ['prayer' => mc_prayer_now($conn)];
}

/** The member's answer to the reminder: 'done' (prayed, or not now) or 'snooze'. */
function pr_answer(mysqli $conn, int $memberId, string $answer): void
{
    $now = church_now();
    $current = pr_current_slot(pr_settings($conn, $memberId), $now);
    if (!$current) return;
    if ($answer === 'snooze') {
        $value = $now->modify('+' . PR_SNOOZE_MINUTES . ' minutes')->format('Y-m-d H:i:s');
        $sql = 'INSERT INTO member_prayer_reminders(member_id,snooze_until) VALUES(?,?) ON DUPLICATE KEY UPDATE snooze_until=VALUES(snooze_until)';
    } else {
        $value = $current['slot'];
        $sql = 'INSERT INTO member_prayer_reminders(member_id,last_slot) VALUES(?,?) ON DUPLICATE KEY UPDATE last_slot=VALUES(last_slot),snooze_until=NULL';
    }
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('is', $memberId, $value);
    $stmt->execute();
    $stmt->close();
}
