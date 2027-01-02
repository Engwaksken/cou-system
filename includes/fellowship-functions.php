<?php
declare(strict_types=1);

/**
 * Growing in faith together, for the member pages and the app: devotionals, weekly readings, Bible studies and
 * discipleship lessons that leaders publish; testimonies and prayer requests that members send and leaders review.
 * Tables: database/faith_growth.sql. Every member sees the same content, whatever they give.
 */
require_once __DIR__ . '/member-content-functions.php';
require_once __DIR__ . '/voice-notes.php';

/** Kinds of faith content. 'dated' ones belong to a day or week; the others are lessons of a series. */
const FAITH_TYPES = [
    'devotional'   => ['label' => 'Daily Devotionals',  'one' => 'Devotional',        'icon' => 'fa-sun',           'dated' => true,  'empty' => 'No devotional has been published yet.'],
    'reading'      => ['label' => 'Weekly Readings',    'one' => 'Weekly Reading',    'icon' => 'fa-calendar-week', 'dated' => true,  'empty' => 'The readings for the week will appear here.'],
    'study'        => ['label' => 'Bible Study',        'one' => 'Bible Study Lesson', 'icon' => 'fa-book-open',    'dated' => false, 'empty' => 'No Bible study lesson has been published yet.'],
    'discipleship' => ['label' => 'Discipleship',       'one' => 'Discipleship Lesson', 'icon' => 'fa-shoe-prints', 'dated' => false, 'empty' => 'No discipleship programme has been published yet.'],
];
const FELLOWSHIP_MAX_WAITING = 5;

/** Published items of one kind, each with the member's Amen: newest first when dated, otherwise by series and lesson. */
function fw_faith_items(mysqli $conn, int $memberId, string $type, int $limit = 60): array
{
    if (!isset(FAITH_TYPES[$type]) || !access_table_exists($conn, 'faith_content')) return [];
    $today = church_now()->format('Y-m-d');
    $order = FAITH_TYPES[$type]['dated'] ? 'content_date DESC, id DESC' : "COALESCE(series,''), COALESCE(lesson_no,0), id";
    $result = $conn->query("SELECT * FROM faith_content WHERE content_type='$type' AND status='Published' AND (content_date IS NULL OR content_date<='$today') ORDER BY $order LIMIT $limit");
    $items = [];
    foreach ($result as $row) {
        $items[] = ['id' => (int)$row['id'], 'type' => $type, 'title' => $row['title'], 'series' => (string)$row['series'], 'lesson_no' => (int)$row['lesson_no'],
            'date' => (string)($row['content_date'] ?? ''), 'reference' => (string)$row['scripture_reference'], 'body' => $row['body'],
            'questions' => (string)$row['questions'], 'prayer_point' => (string)$row['prayer_point']];
    }
    return fw_with_amens($conn, $memberId, 'faith', $items);
}

function fw_with_amens(mysqli $conn, int $memberId, string $type, array $items): array
{
    $amens = mc_amens($conn, $memberId, $type, array_map(static fn($i) => (string)$i['id'], $items));
    foreach ($items as &$item) $item['amen'] = $amens[(string)$item['id']] ?? null;
    return $items;
}

/** Today's devotional, or null when none is published for today. */
function fw_today_devotional(mysqli $conn, int $memberId): ?array
{
    $latest = fw_faith_items($conn, $memberId, 'devotional', 1)[0] ?? null;
    return $latest && $latest['date'] === church_now()->format('Y-m-d') ? $latest : null;
}

function fw_name(array $row): string
{
    return (int)$row['show_name'] === 1 ? trim((string)$row['full_name']) : 'A church member';
}

/** Testimonies that leaders approved, newest first. */
function fw_testimonies(mysqli $conn, int $memberId, int $limit = 50): array
{
    if (!access_table_exists($conn, 'member_testimonies')) return [];
    $items = [];
    foreach ($conn->query("SELECT t.*, m.full_name FROM member_testimonies t JOIN members m ON m.id=t.member_id WHERE t.status='Approved' ORDER BY t.reviewed_at DESC, t.id DESC LIMIT $limit") as $row) {
        $items[] = ['id' => (int)$row['id'], 'title' => $row['title'], 'body' => $row['body'], 'by' => fw_name($row), 'date' => substr((string)($row['reviewed_at'] ?? $row['created_at']), 0, 10), 'voice_seconds' => fw_voice_seconds($row)];
    }
    return fw_with_amens($conn, $memberId, 'testimony', $items);
}

/** Requests on the church's prayer list: the member chose to share them and a leader agreed. */
function fw_prayer_list(mysqli $conn, int $memberId, int $limit = 50): array
{
    if (!access_table_exists($conn, 'member_prayer_requests')) return [];
    $items = [];
    foreach ($conn->query("SELECT r.*, m.full_name FROM member_prayer_requests r JOIN members m ON m.id=r.member_id
            WHERE r.share_with='Church' AND r.on_wall=1 AND r.status IN ('Praying','Answered') ORDER BY r.status='Answered', r.reviewed_at DESC, r.id DESC LIMIT $limit") as $row) {
        $items[] = ['id' => (int)$row['id'], 'title' => $row['title'], 'body' => $row['body'], 'by' => fw_name($row), 'date' => substr((string)$row['created_at'], 0, 10), 'answered' => $row['status'] === 'Answered', 'voice_seconds' => fw_voice_seconds($row)];
    }
    return fw_with_amens($conn, $memberId, 'request', $items);
}

/** What this member sent, newest first, without the withdrawn ones. $kind: testimony or request. */
function fw_mine(mysqli $conn, int $memberId, string $kind): array
{
    $table = $kind === 'testimony' ? 'member_testimonies' : 'member_prayer_requests';
    if ($memberId <= 0 || !access_table_exists($conn, $table)) return [];
    $says = $kind === 'testimony' ? ['Pending' => 'Waiting for a leader', 'Approved' => 'Shared with the church', 'Declined' => 'Not shared']
        : ['Pending' => 'Sent to the church leaders', 'Praying' => 'We are praying with you', 'Answered' => 'Answered'];
    return array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'title' => $row['title'], 'body' => $row['body'], 'status' => $row['status'], 'status_text' => $says[$row['status']],
        'date' => substr((string)$row['created_at'], 0, 10), 'reply' => (string)($row['reply'] ?? ''), 'share' => ($row['share_with'] ?? '') === 'Church', 'voice_seconds' => fw_voice_seconds($row)],
        mc_member_rows($conn, "SELECT * FROM $table WHERE member_id=? AND status<>'Withdrawn' ORDER BY id DESC LIMIT 50", $memberId));
}

/** Length of a row's voice note, or 0 when it has none. */
function fw_voice_seconds(array $row): int
{
    return ($row['voice_file'] ?? null) ? max(1, (int)$row['voice_seconds']) : 0;
}

/** Whether voice notes can be sent: database/fellowship_voice_notes.sql has been run. */
function fw_voice_ready(mysqli $conn): bool
{
    foreach (['member_testimonies', 'member_prayer_requests'] as $table) {
        if (!access_table_exists($conn, $table) || $conn->query("SHOW COLUMNS FROM $table LIKE 'voice_file'")->num_rows === 0) return false;
    }
    return true;
}

/** The recording of a testimony or request, for its sender, for members once it is shared, and for the leaders who review it. */
function fw_voice_path(mysqli $conn, int $memberId, string $kind, int $id, bool $isLeader = false): ?string
{
    if ($id < 1 || !fw_voice_ready($conn)) return null;
    $table = $kind === 'testimony' ? 'member_testimonies' : 'member_prayer_requests';
    $row = $conn->query("SELECT member_id, voice_file FROM $table WHERE id=$id AND status<>'Withdrawn'")->fetch_assoc();
    if (!$row) return null;
    $mine = $memberId > 0 && (int)$row['member_id'] === $memberId;
    return $mine || $isLeader || mc_fellowship_exists($conn, $kind, (string)$id) ? voice_file($row['voice_file']) : null;
}

/**
 * Saves a testimony or prayer request, written or as a voice note, for leaders to review. $voice is an entry of
 * $_FILES. Throws a message for the member when it cannot.
 */
function fw_send(mysqli $conn, int $memberId, string $kind, string $title, string $body, bool $showName, bool $shareWithChurch, ?array $voice = null, int $voiceSeconds = 0): void
{
    $table = $kind === 'testimony' ? 'member_testimonies' : 'member_prayer_requests';
    if ($memberId <= 0 || !access_table_exists($conn, $table)) throw new RuntimeException('This is not available yet. Please speak to the church office.');
    $title = trim($title);
    $body = trim(str_replace("\r\n", "\n", $body));
    if ($voice !== null && !fw_voice_ready($conn)) throw new RuntimeException('Voice notes are not available yet. Please write your message instead.');
    if ($title === '' || ($body === '' && $voice === null)) throw new RuntimeException('Write a short title and your ' . ($kind === 'testimony' ? 'testimony' : 'prayer request') . '.');
    if (mb_strlen($title) > 180 || mb_strlen($body) > 5000) throw new RuntimeException('Keep the title under 180 characters and the message under 5,000.');
    $waiting = (int)mc_member_rows($conn, "SELECT COUNT(*) AS n FROM $table WHERE member_id=? AND status='Pending'", $memberId)[0]['n'];
    if ($waiting >= FELLOWSHIP_MAX_WAITING) throw new RuntimeException('You already have ' . FELLOWSHIP_MAX_WAITING . ' waiting for a leader to read. Please wait for a reply first.');
    $values = ['member_id' => $memberId, 'title' => $title, 'body' => $body, 'show_name' => (int)$showName];
    if ($kind !== 'testimony') $values['share_with'] = $shareWithChurch ? 'Church' : 'Leaders';
    if ($voice !== null) {
        voice_check($voice);
        $values['voice_file'] = voice_store($voice);
        $values['voice_seconds'] = max(1, min(VOICE_MAX_SECONDS, $voiceSeconds));
    }
    $saved = false;
    try {
        $stmt = $conn->prepare("INSERT INTO $table(" . implode(',', array_keys($values)) . ') VALUES(' . implode(',', array_fill(0, count($values), '?')) . ')');
        $stmt->bind_param(implode('', array_map(static fn($v) => is_int($v) ? 'i' : 's', $values)), ...array_values($values));
        $saved = $stmt->execute();
        $stmt->close();
    } finally {
        // A recording without its request would never be seen again.
        if (!$saved && isset($values['voice_file'])) @unlink(voice_folder() . '/' . $values['voice_file']);
    }
    if (!$saved) throw new RuntimeException('It could not be saved. Please try again.');
}

/** The member takes back what they sent ($status Withdrawn), or says a prayer was answered (Answered). False when it is not theirs. */
function fw_set_mine(mysqli $conn, int $memberId, string $kind, int $id, string $status): bool
{
    $table = $kind === 'testimony' ? 'member_testimonies' : 'member_prayer_requests';
    if (!in_array($status, $kind === 'testimony' ? ['Withdrawn'] : ['Withdrawn', 'Answered'], true) || !access_table_exists($conn, $table)) return false;
    $stmt = $conn->prepare("UPDATE $table SET status=? WHERE id=? AND member_id=? AND status<>'Withdrawn'");
    $stmt->bind_param('sii', $status, $id, $memberId);
    $stmt->execute();
    $done = $stmt->affected_rows > 0;
    $stmt->close();
    return $done;
}
