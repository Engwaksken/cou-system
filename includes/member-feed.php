<?php
declare(strict_types=1);

/**
 * Building blocks for the member pages that read like a feed: the Amen / Share bar, service summary posts
 * and the phone tab bar. Styles are in assets/css/member-ui.css and behaviour in assets/js/member-ui.js.
 */

function mf_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Token for the small member actions (Amen, and the daily reading). */
function member_csrf(): string
{
    if (empty($_SESSION['word_csrf'])) $_SESSION['word_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['word_csrf'];
}

function member_csrf_ok(): bool
{
    return !empty($_SESSION['word_csrf']) && hash_equals((string)$_SESSION['word_csrf'], (string)($_POST['csrf_token'] ?? ''));
}

/** "Today", "Yesterday", "4 days ago", then the date. */
function member_ago(string $date): string
{
    $days = (int)(new DateTimeImmutable(substr($date, 0, 10)))->diff(new DateTimeImmutable(church_now()->format('Y-m-d')))->format('%r%a');
    if ($days === 0) return 'Today';
    if ($days === 1) return 'Yesterday';
    return $days > 1 && $days < 7 ? "$days days ago" : date('j M Y', strtotime($date));
}

/** Amen button with its count. $amen is one entry of mc_amens(), or null when Amens are not set up. */
function member_amen_button(string $type, string $key, ?array $amen, string $class = 'mf-action'): void
{
    if ($amen === null) return;
    ?>
    <button type="button" class="<?= mf_e($class) ?>" data-amen="<?= mf_e($type) ?>" data-key="<?= mf_e($key) ?>" data-token="<?= mf_e(member_csrf()) ?>" data-url="<?= mf_e(BASE_URL . 'member/amen.php') ?>" aria-pressed="<?= $amen['mine'] ? 'true' : 'false' ?>"><i class="fas fa-hands-praying" aria-hidden="true"></i> <span>Amen</span> <b data-amen-count<?= $amen['count'] ? '' : ' hidden' ?>><?= number_format($amen['count']) ?></b></button>
    <?php
}

/** Share: opens the choices in assets/js/member-ui.js (WhatsApp, Telegram, SMS, email, copy, other apps); without scripts, WhatsApp. */
function member_share_button(string $text, string $class = 'mf-action'): void
{
    ?><a class="<?= mf_e($class) ?>" href="https://wa.me/?text=<?= rawurlencode($text) ?>" data-share="<?= mf_e($text) ?>" target="_blank" rel="noopener"><i class="fas fa-share-nodes" aria-hidden="true"></i> <span>Share</span></a><?php
}

/** Player for the voice note of a testimony or prayer request; nothing when it has none. */
function member_voice_player(string $kind, int $id, int $seconds): void
{
    if ($seconds < 1) return;
    ?><p class="mf-voice"><span><i class="fas fa-microphone" aria-hidden="true"></i> Voice note, <?= sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60) ?></span><audio controls preload="none" aria-label="Voice note" src="<?= mf_e(BASE_URL . 'member/fellowship-voice.php?' . http_build_query(['kind' => $kind, 'id' => $id])) ?>"></audio></p><?php
}

/** Address that opens a new note, with a title already filled in. */
function member_note_url(string $title): string
{
    return BASE_URL . 'member/notebook.php?' . http_build_query(['new' => 1, 'title' => mb_strimwidth($title, 0, 180, '…')]);
}

function member_note_button(string $title, string $class = 'mf-action', string $label = 'Note'): void
{
    ?><a class="<?= mf_e($class) ?>" href="<?= mf_e(member_note_url($title)) ?>"><i class="fas fa-pen" aria-hidden="true"></i> <span><?= mf_e($label) ?></span></a><?php
}

/** Lines of text as a list, without the numbers or bullets they were typed with. */
function member_lines(string $text): array
{
    return array_values(array_filter(array_map(static fn($line) => trim(preg_replace('/^\s*(?:\d{1,2}[.)]|[-*•])\s+/u', '', $line)), explode("\n", $text)), static fn($line) => $line !== ''));
}

/** Reflection questions, with a link to write the answers in the notebook, and prayer points. */
function member_reflect(string $questions, string $prayer, string $title): void
{
    if (trim($questions) !== ''): ?><div class="mf-reflect"><strong><i class="fas fa-circle-question" aria-hidden="true"></i> Think about it</strong><ol><?php foreach (member_lines($questions) as $line): ?><li><?= mf_e($line) ?></li><?php endforeach; ?></ol><a href="<?= mf_e(member_note_url($title)) ?>">Write my answers</a></div><?php endif;
    if (trim($prayer) !== ''): ?><div class="mf-reflect"><strong><i class="fas fa-hands-praying" aria-hidden="true"></i> Pray</strong><ul><?php foreach (member_lines($prayer) as $line): ?><li><?= mf_e($line) ?></li><?php endforeach; ?></ul></div><?php endif;
}

/** A devotional, weekly reading or lesson as a post. $item is a row of fw_faith_items(). */
function member_faith_post(array $item): void
{
    $type = FAITH_TYPES[$item['type']];
    $when = $item['date'] !== '' ? ($item['type'] === 'reading' ? 'Week of ' . date('j M Y', strtotime($item['date'])) : member_ago($item['date']))
        : implode(' · ', array_filter([$item['series'], $item['lesson_no'] ? 'Lesson ' . $item['lesson_no'] : '']));
    ?>
    <article class="mf-post" id="faith-<?= $item['id'] ?>" data-search="<?= mf_e(mb_strtolower(implode(' ', [$item['title'], $item['series'], $item['reference'], $item['body']]))) ?>">
        <header><span class="mf-avatar" aria-hidden="true"><i class="fas <?= $type['icon'] ?>"></i></span><div><strong><?= mf_e($type['one']) ?></strong><small><?= mf_e($when) ?></small></div></header>
        <h3><?= mf_e($item['title']) ?></h3>
        <?php if ($item['reference'] !== ''): ?><p class="mf-readings"><i class="fas fa-book-bible" aria-hidden="true"></i> <?= mf_e($item['reference']) ?></p><?php endif; ?>
        <div class="mf-text" data-clamp><?= nl2br(mf_e($item['body'])) ?></div>
        <?php member_reflect($item['questions'], $item['prayer_point'], $item['title']); ?>
        <footer><?php member_amen_button('faith', (string)$item['id'], $item['amen']); member_share_button($item['title'] . "\n" . ($item['reference'] !== '' ? $item['reference'] . "\n" : '') . "\n" . $item['body']); member_note_button($item['title']); ?></footer>
    </article>
    <?php
}

/** One service summary as a post. $s is a row of mc_service_summaries(). */
function member_service_post(array $s, ?array $amen): void
{
    $title = $s['sermon_title'] ?: ($s['theme'] ?: $s['title']);
    $by = $s['preacher'] !== '' ? $s['preacher'] : $s['title'];
    $share = $title . "\n" . ($s['readings'] !== '' ? 'Readings: ' . $s['readings'] . "\n" : '') . ($s['lessons'] !== '' ? $s['lessons'] : $s['recommendations']);
    ?>
    <article class="mf-post" id="service-<?= (int)$s['id'] ?>" data-search="<?= mf_e(mb_strtolower(implode(' ', [$s['title'], $s['sermon_title'], $s['theme'], $s['preacher'], $s['readings'], $s['lessons'], $s['memory_verse']]))) ?>">
        <header>
            <span class="mf-avatar" aria-hidden="true"><?= mf_e(mb_strtoupper(mb_substr(preg_replace('/^(the|rev|revd|reverend|canon|can|ven|pastor|pr|dr|mr|mrs|ms|bishop)\b\.?\s+/i', '', $by), 0, 1))) ?></span>
            <div><strong><?= mf_e($by) ?></strong><small><?= mf_e(($s['preacher'] !== '' ? $s['title'] . ' · ' : '') . member_ago($s['service_date'])) ?></small></div>
        </header>
        <?php if ($s['image_url'] !== ''): ?><img class="mf-image" src="<?= mf_e($s['image_url']) ?>" alt="" loading="lazy"><?php endif; ?>
        <h3><?= mf_e($title) ?></h3>
        <?php if ($s['theme'] !== '' && $s['theme'] !== $title): ?><p class="mf-theme">Theme: <?= mf_e($s['theme']) ?></p><?php endif; ?>
        <?php if ($s['readings'] !== ''): ?><p class="mf-readings"><i class="fas fa-book-bible" aria-hidden="true"></i> <?= mf_e($s['readings']) ?></p><?php endif; ?>
        <?php if ($s['lessons'] !== ''): ?><div class="mf-text" data-clamp><?= nl2br(mf_e($s['lessons'])) ?></div><?php endif; ?>
        <?php if ($s['memory_verse'] !== ''): ?><blockquote class="mf-memory"><strong><i class="fas fa-book-bible" aria-hidden="true"></i> Memory verse</strong><p><?= nl2br(mf_e($s['memory_verse'])) ?></p></blockquote><?php endif; ?>
        <?php if ($s['recommendations'] !== ''): ?><div class="mf-live"><strong><i class="fas fa-seedling" aria-hidden="true"></i> Live it this week</strong><p><?= nl2br(mf_e($s['recommendations'])) ?></p></div><?php endif; ?>
        <?php member_reflect($s['questions'], $s['prayer_points'], $title); ?>
        <footer>
            <?php member_amen_button('summary', (string)$s['id'], $amen); member_share_button($share); member_note_button($title); ?>
            <?php if ($s['recording_url'] !== ''): ?><a class="mf-action" href="<?= mf_e($s['recording_url']) ?>" target="_blank" rel="noopener"><i class="fas fa-circle-play" aria-hidden="true"></i> <span>Watch</span></a><?php endif; ?>
        </footer>
    </article>
    <?php
}

/** Tab bar at the bottom of member pages on phones, like a phone app. */
function member_tab_bar(): void
{
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $tabs = [['dashboard.php', 'fa-house', 'Home'], ['member/daily-word.php', 'fa-book-bible', 'Word'], ['member/prayers.php', 'fa-hands-praying', 'Pray'], ['member/service-summary.php', 'fa-church', 'Services'], ['member/notebook.php', 'fa-pen', 'Notes']];
    ?>
    <nav class="mf-tabbar" aria-label="Main pages">
        <?php foreach ($tabs as [$url, $icon, $label]): $here = basename($url) === $page; ?>
        <a href="<?= mf_e(BASE_URL . $url) ?>"<?= $here ? ' class="active" aria-current="page"' : '' ?>><i class="fas <?= $icon ?>" aria-hidden="true"></i><span><?= $label ?></span></a>
        <?php endforeach; ?>
        <button type="button" data-open-menu><i class="fas fa-bars" aria-hidden="true"></i><span>Menu</span></button>
    </nav>
    <?php
}

/** The prayer time popup, hidden until assets/js/member-ui.js opens it at one of the member's prayer times. */
function member_prayer_popup(mysqli $conn): void
{
    require_once __DIR__ . '/member-content-functions.php';
    require_once __DIR__ . '/prayer-reminders.php';
    $status = pr_status($conn, current_member_id());
    if ($status === null) return;
    ?>
    <dialog class="pr-dialog" id="prayerReminder" aria-labelledby="prayerReminderTitle" data-url="<?= mf_e(BASE_URL . 'member/prayer-reminder.php') ?>" data-page="<?= mf_e(BASE_URL . 'member/prayers.php') ?>" data-token="<?= mf_e(member_csrf()) ?>" data-status="<?= mf_e(json_encode($status)) ?>">
        <span class="pr-bell" aria-hidden="true"><i class="fas fa-hands-praying"></i></span>
        <h2 id="prayerReminderTitle">It is time to pray</h2>
        <p data-prayer-title></p>
        <button type="button" class="mp-start" data-reminder="pray"><i class="fas fa-hands-praying" aria-hidden="true"></i> Pray now</button>
        <div class="pr-later"><button type="button" data-reminder="snooze">In <?= PR_SNOOZE_MINUTES ?> minutes</button><button type="button" data-reminder="done">Not now</button></div>
        <a href="<?= mf_e(BASE_URL . 'member/notifications.php') ?>">Change my prayer times</a>
    </dialog>
    <?php
}
