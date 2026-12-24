<?php
declare(strict_types=1);

/**
 * Shared rules for member-facing church content: Health/Education department tips,
 * dashboard Bible verses, Church Prayers, Orders of Service and Church Songs.
 * Tables are created by database/member_content.sql.
 */

const MC_STATUSES = ['Draft', 'Published'];
const MC_COPYRIGHT_STATUSES = ['Not Entered', 'Public Domain', 'Licensed', 'Permission Granted'];

function mc_tip_departments(): array
{
    return [
        'health'    => ['label' => 'Health Department',    'short' => 'Health Tips',    'icon' => 'fa-heart-pulse',      'permission' => 'health_tips.manage'],
        'education' => ['label' => 'Education Department', 'short' => 'Education Tips', 'icon' => 'fa-graduation-cap', 'permission' => 'education_tips.manage'],
    ];
}

function mc_valid_department(string $department): bool
{
    return array_key_exists($department, mc_tip_departments());
}

function mc_can_manage_tips(string $department): bool
{
    $departments = mc_tip_departments();
    return isset($departments[$department]) && current_user_can($departments[$department]['permission']);
}

/** Department keys the current user may manage, in display order. */
function mc_manageable_departments(): array
{
    return array_values(array_filter(array_keys(mc_tip_departments()), 'mc_can_manage_tips'));
}

/** Recognized languages used by communities in Uganda. */
function mc_ugandan_languages(): array
{
    return ['Acholi','Alur','Ateso','Dhopadhola (Japadhola)','English','Ik','Kakwa','Karamojong (Ngakarimojong)','Kebu','Kumam','Kupsabiny (Sebei)','Lango','Lugbara','Luganda','Lugisu (Lumasaba)','Lunyole (Nyole)','Lusoga',"Ma'di",'Nubi','Nyangia','Runyankole','Rukiga','Runyoro','Rutooro','Samia','Other'];
}

/** Worship resource pages, keyed by page, with the permission that manages each. */
function mc_worship_pages(): array
{
    return [
        'verses'           => ['label' => 'Bible Verses',     'icon' => 'fa-book-bible',  'href' => 'verses.php',           'permission' => 'bible_verses.manage'],
        'faith'            => ['label' => 'Faith Lessons',    'icon' => 'fa-seedling',    'href' => 'faith.php',            'permission' => 'faith_content.manage'],
        'testimonies'      => ['label' => 'Testimonies',      'icon' => 'fa-comment-dots', 'href' => 'fellowship.php?tab=testimonies', 'permission' => 'testimonies.manage'],
        'requests'         => ['label' => 'Prayer Requests',  'icon' => 'fa-hands-praying', 'href' => 'fellowship.php?tab=requests', 'permission' => 'prayer_requests.manage'],
        'prayers'          => ['label' => 'Church Prayers',   'icon' => 'fa-praying-hands','href' => 'prayers.php',          'permission' => 'prayers.manage'],
        'order_of_service' => ['label' => 'Order of Service', 'icon' => 'fa-list-ol',     'href' => 'order-of-service.php', 'permission' => 'order_of_service.manage'],
        'hymns'            => ['label' => 'Church Songs',     'icon' => 'fa-music',       'href' => 'hymns.php',            'permission' => 'hymns.manage'],
    ];
}

/** Tabs linking the worship resource pages the current user may manage. */
function mc_worship_tabs(string $active): void
{
    $pages = array_filter(mc_worship_pages(), fn($p) => current_user_can($p['permission']));
    if (count($pages) < 2) return;
    echo '<div class="mc-tabs">';
    foreach ($pages as $key => $p) {
        echo '<a class="' . ($key === $active ? 'active' : '') . '" href="' . htmlspecialchars($p['href'], ENT_QUOTES, 'UTF-8') . '"><i class="fas ' . htmlspecialchars($p['icon'], ENT_QUOTES, 'UTF-8') . '"></i> ' . htmlspecialchars($p['label'], ENT_QUOTES, 'UTF-8') . '</a>';
    }
    echo '</div>';
}

function mc_tables_ready(mysqli $conn, array $tables): bool
{
    foreach ($tables as $table) {
        if (!access_table_exists($conn, $table)) return false;
    }
    return true;
}

/** Trimmed POST text; throws when required and empty or longer than $max characters. */
function mc_post_text(string $key, string $label, int $max, bool $required = false): string
{
    $value = trim(str_replace("\r\n", "\n", (string)($_POST[$key] ?? '')));
    if ($required && $value === '') throw new RuntimeException($label . ' is required.');
    if (mb_strlen($value) > $max) throw new RuntimeException($label . ' must be ' . number_format($max) . ' characters or fewer.');
    return $value;
}

function mc_post_status(): string
{
    $status = (string)($_POST['status'] ?? 'Draft');
    return in_array($status, MC_STATUSES, true) ? $status : 'Draft';
}

function mc_post_date(string $key, string $label, bool $required = false): ?string
{
    $value = trim((string)($_POST[$key] ?? ''));
    if ($value === '') {
        if ($required) throw new RuntimeException($label . ' is required.');
        return null;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) throw new RuntimeException('Enter a valid ' . strtolower($label) . '.');
    return $value;
}

function mc_post_time(string $key, string $label): ?string
{
    $value = trim((string)($_POST[$key] ?? ''));
    if ($value === '') return null;
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $value)) throw new RuntimeException('Enter a valid ' . strtolower($label) . '.');
    return strlen($value) === 5 ? $value . ':00' : $value;
}

/**
 * Publication date to store after a save: set when content becomes Published,
 * kept while it stays Published, and cleared when it is unpublished.
 */
function mc_published_at(string $newStatus, ?string $oldStatus, ?string $oldPublishedAt): ?string
{
    if ($newStatus !== 'Published') return null;
    if ($oldStatus === 'Published' && $oldPublishedAt) return $oldPublishedAt;
    return date('Y-m-d H:i:s');
}

function mc_format_date(?string $value, string $format = 'd M Y'): string
{
    $value = trim((string)$value);
    if ($value === '' || str_starts_with($value, '0000-00-00')) return '-';
    $timestamp = strtotime($value);
    return $timestamp === false ? '-' : date($format, $timestamp);
}

/** Published verses that may be shown today, newest scheduled first, undated ones last. */
function mc_published_verses(mysqli $conn): array
{
    if (!access_table_exists($conn, 'bible_verses')) return [];
    $result = $conn->query(
        "SELECT * FROM bible_verses
         WHERE status='Published' AND (display_date IS NULL OR display_date<='" . church_now()->format('Y-m-d') . "')
         ORDER BY display_date IS NULL, display_date DESC, published_at DESC, id DESC"
    );
    $verses = [];
    while ($result && $row = $result->fetch_assoc()) {
        // reflection and prayer_point are added by database/word_and_finance_access.sql.
        $verses[] = [
            'id' => (int)$row['id'],
            'reference' => (string)$row['reference'],
            'verse_text' => (string)$row['verse_text'],
            'translation' => (string)$row['translation'],
            'display_date' => $row['display_date'],
            'reflection' => trim((string)($row['reflection'] ?? '')),
            'prayer_point' => trim((string)($row['prayer_point'] ?? '')),
        ];
    }
    return $verses;
}

/** Built-in verses (includes/daily-verses.php) in the same form as the church's own; their id is 0. */
function mc_builtin_verses(): array
{
    return array_map(static fn(array $v): array => [
        'id' => 0, 'reference' => $v[0], 'verse_text' => $v[1], 'translation' => 'KJV', 'display_date' => null,
        'reflection' => $v[2], 'prayer_point' => $v[3],
    ], require __DIR__ . '/daily-verses.php');
}

/**
 * The Word for today: the verse scheduled for today or, when none is, an automatic one that changes every day,
 * from the church's undated verses followed by the built-in ones. There is always one.
 */
function mc_daily_word(mysqli $conn, ?array $verses = null): array
{
    $verses ??= mc_published_verses($conn);
    $today = church_now()->format('Y-m-d');
    foreach ($verses as $verse) if ($verse['display_date'] === $today) return $verse;
    $own = array_values(array_filter($verses, fn($v) => $v['display_date'] === null));
    usort($own, fn($a, $b) => $a['id'] <=> $b['id']);
    $used = array_column($own, 'reference');
    $pool = array_merge($own, array_values(array_filter(mc_builtin_verses(), fn($v) => !in_array($v['reference'], $used, true))));
    $day = (int)(new DateTimeImmutable('1970-01-01'))->diff(new DateTimeImmutable($today))->days;
    return $pool[$day % count($pool)];
}

/** Records that the member read the Word for Today, and says their Amen to it. False when reading days are not set up. */
function mc_mark_word_read(mysqli $conn, int $memberId): bool
{
    if ($memberId <= 0 || !access_table_exists($conn, 'member_word_reads')) return false;
    $today = church_now()->format('Y-m-d');
    $queries = ['INSERT IGNORE INTO member_word_reads(member_id,read_on) VALUES(?,?)'];
    if (access_table_exists($conn, 'member_amens')) $queries[] = "INSERT IGNORE INTO member_amens(member_id,item_key,item_type) VALUES(?,?,'word')";
    foreach ($queries as $sql) {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('is', $memberId, $today);
        $stmt->execute();
        $stmt->close();
    }
    return true;
}

/** The member's reading: this week (Sunday to Saturday), days in a row, this month, in all and a short message; null when not set up. */
function mc_word_reading(mysqli $conn, int $memberId): ?array
{
    if ($memberId <= 0 || !access_table_exists($conn, 'member_word_reads')) return null;
    $read = array_flip(array_column(mc_member_rows($conn, 'SELECT read_on FROM member_word_reads WHERE member_id=? ORDER BY read_on DESC LIMIT 400', $memberId), 'read_on'));
    $now = church_now();
    $today = $now->format('Y-m-d');
    $readToday = isset($read[$today]);
    // Today does not break the run until it is over.
    $day = $readToday ? $now : $now->modify('-1 day');
    for ($streak = 0; isset($read[$day->format('Y-m-d')]); $day = $day->modify('-1 day')) $streak++;

    $sunday = $now->modify('-' . $now->format('w') . ' days');
    $week = [];
    for ($i = 0; $i < 7; $i++) {
        $date = $sunday->modify("+$i days")->format('Y-m-d');
        $week[] = ['date' => $date, 'read' => isset($read[$date]), 'today' => $date === $today];
    }
    if ($streak >= 2) $message = $readToday ? "$streak days in a row. Keep going!" : "$streak days in a row. Read today to keep going.";
    else $message = $readToday ? 'Well done. See you again tomorrow!' : 'Take a moment with God today.';
    $month = count(array_filter(array_keys($read), static fn($date) => str_starts_with((string)$date, $now->format('Y-m'))));
    $total = (int)(mc_member_rows($conn, 'SELECT COUNT(*) AS days FROM member_word_reads WHERE member_id=?', $memberId)[0]['days'] ?? 0);
    return ['read_today' => $readToday, 'streak' => $streak, 'message' => $message, 'week' => $week, 'month' => $month, 'total' => $total];
}

/**
 * SQL that leaves out entries meant for departments the member is not in. $map is the table of an entry's departments,
 * $key its column for the entry, $id the entry's own id column. Member 0 gets only what is for everyone.
 */
function mc_audience_sql(mysqli $conn, string $map, string $key, string $id, int $memberId): string
{
    if (!access_table_exists($conn, $map)) return '';
    $mine = access_table_exists($conn, 'department_members')
        ? " OR EXISTS (SELECT 1 FROM $map ad JOIN department_members dm ON dm.dept_id=ad.department_id WHERE ad.$key=$id AND dm.member_id=$memberId)" : '';
    return " AND (NOT EXISTS (SELECT 1 FROM $map ad WHERE ad.$key=$id)$mine)";
}

/** The next church programs and events, soonest first. */
function mc_coming_up(mysqli $conn, int $limit = 4, int $memberId = 0): array
{
    $today = church_now()->format('Y-m-d');
    $items = [];
    if (access_table_exists($conn, 'church_programs')) {
        $result = $conn->query("SELECT title, program_date AS date, start_time AS time, venue FROM church_programs
            WHERE program_date>='$today' AND COALESCE(status,'Published') NOT IN ('Cancelled','Draft')" . mc_audience_sql($conn, 'church_program_departments', 'program_id', 'church_programs.id', $memberId) . " ORDER BY program_date, start_time LIMIT $limit");
        while ($result && $row = $result->fetch_assoc()) $items[] = $row;
    }
    if (access_table_exists($conn, 'events')) {
        $result = $conn->query("SELECT title, event_date AS date, event_time AS time, venue FROM events WHERE event_date>='$today' ORDER BY event_date, event_time LIMIT $limit");
        while ($result && $row = $result->fetch_assoc()) $items[] = $row;
    }
    usort($items, fn($a, $b) => strcmp($a['date'] . $a['time'], $b['date'] . $b['time']));
    return array_slice($items, 0, $limit);
}

/** Verses for the dashboards and the app: the Word for today first, then other recent ones. */
function mc_dashboard_verses(mysqli $conn, int $limit = 3): array
{
    $verses = mc_published_verses($conn);
    $today = mc_daily_word($conn, $verses);
    $others = array_filter($verses, fn($v) => $v['id'] !== $today['id']);
    return array_slice(array_merge([$today], array_values($others)), 0, $limit);
}

/**
 * Summaries of past services for members, newest first: theme, readings, lessons and recommendations.
 * Drafts, cancelled services and services for departments the member is not in are left out.
 */
function mc_service_summaries(mysqli $conn, int $memberId, int $limit = 20): array
{
    if (!access_table_exists($conn, 'church_services')) return [];
    $columns = [];
    $result = $conn->query('SHOW COLUMNS FROM church_services');
    while ($result && $row = $result->fetch_assoc()) $columns[(string)$row['Field']] = true;

    $audience = '';
    if (isset($columns['audience']) && access_table_exists($conn, 'church_service_departments') && access_table_exists($conn, 'department_members')) {
        $audience = " AND (s.audience<>'Selected Departments' OR EXISTS (SELECT 1 FROM church_service_departments sd
            JOIN department_members dm ON dm.dept_id=sd.department_id WHERE sd.service_id=s.id AND dm.member_id=" . $memberId . '))';
    }
    $result = $conn->query("SELECT s.* FROM church_services s
        WHERE s.service_date<='" . church_now()->format('Y-m-d') . "' AND s.status NOT IN ('Draft','Cancelled','Upcoming')$audience
        ORDER BY s.service_date DESC, s.service_time DESC, s.id DESC LIMIT 200");
    $summaries = [];
    while ($result && $row = $result->fetch_assoc()) {
        $recording = trim((string)($row['recording_path'] ?? $row['recording_link'] ?? ''));
        if ($recording !== '' && !preg_match('~^https?://~i', $recording)) $recording = BASE_URL . ltrim($recording, '/');
        $image = trim((string)($row['thumbnail_path'] ?? ''));
        if ($image !== '' && !preg_match('~^https?://~i', $image)) $image = BASE_URL . ltrim($image, '/');
        $summary = [
            'id' => (int)$row['id'],
            'title' => (string)$row['service_title'],
            'service_type' => (string)($row['service_type'] ?? ''),
            'service_date' => (string)$row['service_date'],
            'preacher' => trim((string)($row['preacher'] ?? '')),
            'theme' => trim((string)($row['theme'] ?? '')),
            'readings' => trim((string)($row['readings'] ?? '')),
            'lessons' => trim((string)($row['lessons_learnt'] ?? '')),
            'recommendations' => trim((string)($row['recommendations'] ?? $row['recommendation_message'] ?? '')),
            // Added by database/faith_growth.sql.
            'sermon_title' => trim((string)($row['sermon_title'] ?? '')),
            'memory_verse' => trim((string)($row['memory_verse'] ?? '')),
            'questions' => trim((string)($row['reflection_questions'] ?? '')),
            'prayer_points' => trim((string)($row['prayer_points'] ?? '')),
            'recording_url' => $recording,
            'image_url' => $image,
        ];
        if ($summary['theme'] . $summary['readings'] . $summary['lessons'] . $summary['recommendations'] . $summary['sermon_title'] . $summary['memory_verse'] . $summary['questions'] . $summary['prayer_points'] === '') continue;
        $summaries[] = $summary;
        if (count($summaries) >= $limit) break;
    }
    return $summaries;
}

/** Rows of a query about one member. */
function mc_member_rows(mysqli $conn, string $sql, int $memberId): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new RuntimeException($conn->error);
    $stmt->bind_param('i', $memberId);
    if (!$stmt->execute()) throw new RuntimeException($stmt->error);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** What a member gave to projects and fundraising campaigns, newest first (My Pledges & Support, and the app). */
function mc_project_contributions(mysqli $conn, int $memberId): array
{
    $rows = [];
    if (access_table_exists($conn, 'contributions') && access_table_exists($conn, 'projects')) {
        $rows = mc_member_rows($conn, "SELECT c.contributed_on AS date, COALESCE(pr.name,'Church project') AS project, c.amount, c.payment_method, c.receipt_no
            FROM contributions c LEFT JOIN projects pr ON pr.id=c.project_id WHERE c.member_id=?", $memberId);
    }
    if (access_table_exists($conn, 'fundraising_collections') && access_table_exists($conn, 'fundraising')) {
        $rows = array_merge($rows, mc_member_rows($conn, "SELECT fc.collection_date AS date, COALESCE(f.title,'Fundraising') AS project, fc.amount, fc.payment_method, fc.receipt_no
            FROM fundraising_collections fc LEFT JOIN fundraising f ON f.id=fc.campaign_id WHERE fc.member_id=?", $memberId));
    }
    usort($rows, fn($a, $b) => strcmp((string)$b['date'], (string)$a['date']));
    return $rows;
}

/** A member's event pledges and the event fees they paid, newest first. Needs includes/pledge-types.php. */
function mc_event_contributions(mysqli $conn, int $memberId): array
{
    $rows = [];
    if (access_table_exists($conn, 'pledges') && pledge_types_ready($conn)) {
        [$typeSelect, $typeJoin] = pledge_purpose_sql($conn);
        foreach (mc_member_rows($conn, "SELECT p.pledge_date, p.pledge_reason, p.amount_pledged, p.amount_paid $typeSelect
            FROM pledges p $typeJoin WHERE p.member_id=? AND p.pledge_type='Event' AND p.status<>'Cancelled'", $memberId) as $p) {
            $rows[] = ['date' => $p['pledge_date'], 'event' => pledge_purpose($p), 'type' => 'Pledge', 'amount_pledged' => $p['amount_pledged'], 'amount_paid' => $p['amount_paid']];
        }
    }
    if (access_table_exists($conn, 'event_attendance') && access_table_exists($conn, 'events')) {
        $column = $conn->query("SHOW COLUMNS FROM event_attendance LIKE 'amount_paid'");
        if ($column && $column->num_rows > 0) {
            foreach (mc_member_rows($conn, 'SELECT e.event_date, e.title, ea.amount_paid FROM event_attendance ea JOIN events e ON e.id=ea.event_id
                WHERE ea.member_id=? AND ea.amount_paid>0', $memberId) as $fee) {
                $rows[] = ['date' => $fee['event_date'], 'event' => $fee['title'], 'type' => 'Event fee', 'amount_pledged' => '', 'amount_paid' => $fee['amount_paid']];
            }
        }
    }
    usort($rows, fn($a, $b) => strcmp((string)$b['date'], (string)$a['date']));
    return $rows;
}

/** Prayers for members: the church's published ones first, then the built-in ones (includes/daily-prayers.php). */
function mc_prayers(mysqli $conn): array
{
    $prayers = [];
    if (access_table_exists($conn, 'church_prayers')) {
        $result = $conn->query("SELECT id, title, prayer_category, prayer_text, scripture_reference FROM church_prayers WHERE status='Published' ORDER BY prayer_category, title");
        while ($result && $row = $result->fetch_assoc()) {
            $prayers[] = ['key' => 'p' . $row['id'], 'category' => trim((string)$row['prayer_category']) ?: 'Church', 'title' => (string)$row['title'],
                'text' => (string)$row['prayer_text'], 'reference' => trim((string)$row['scripture_reference'])];
        }
    }
    foreach (require __DIR__ . '/daily-prayers.php' as [$key, $category, $title, $text, $reference]) {
        $prayers[] = compact('key', 'category', 'title', 'text', 'reference');
    }
    return $prayers;
}

/** The prayer to offer now: a morning or evening one at those hours, otherwise a different one each day. */
function mc_prayer_now(mysqli $conn, ?array $prayers = null): array
{
    $prayers ??= mc_prayers($conn);
    $now = church_now();
    $hour = (int)$now->format('G');
    $time = $hour >= 4 && $hour < 11 ? 'morning' : ($hour >= 11 && $hour < 17 ? '' : 'evening');
    $isTimed = static fn(array $p): bool => preg_match('/morning|evening|night/i', $p['category']) === 1;
    $pool = array_values(array_filter($prayers, static fn($p) => $time === '' ? !$isTimed($p) : stripos($p['category'], $time) !== false));
    if (!$pool) $pool = $prayers;
    return $pool[(int)$now->format('z') % count($pool)];
}

/** Icon and colour for a prayer category: [Font Awesome icon, tone class]. */
function mc_prayer_look(string $category): array
{
    $looks = ['morning' => ['fa-sun', 'gold'], 'midday|noon' => ['fa-cloud-sun', 'gold'], 'evening|night' => ['fa-moon', 'purple'], 'famil|child|marriage' => ['fa-people-roof', 'rose'],
        'church|clergy' => ['fa-church', 'purple'], 'communit|nation|country' => ['fa-people-group', 'blue'], 'heal|sick' => ['fa-hand-holding-medical', 'green'], 'thank' => ['fa-heart', 'rose'],
        'forgiv|repent|confess' => ['fa-dove', 'blue'], 'peace|worr' => ['fa-leaf', 'green'], 'work|stud|exam|school' => ['fa-briefcase', 'gold']];
    foreach ($looks as $pattern => $look) if (preg_match("/$pattern/i", $category)) return $look;
    return ['fa-hands-praying', 'purple'];
}

/** Amens for each key: how many, and whether this member is one of them. Empty for logins without a member record, and until database/member_amens.sql has been run. */
function mc_amens(mysqli $conn, int $memberId, string $type, array $keys): array
{
    if (!$keys || $memberId <= 0 || !access_table_exists($conn, 'member_amens')) return [];
    $amens = array_fill_keys($keys, ['count' => 0, 'mine' => false]);
    $stmt = $conn->prepare('SELECT item_key, COUNT(*) total, SUM(member_id=?) mine FROM member_amens WHERE item_type=? AND item_key IN ('
        . implode(',', array_fill(0, count($keys), '?')) . ') GROUP BY item_key');
    $stmt->bind_param('is' . str_repeat('s', count($keys)), $memberId, $type, ...array_values($keys));
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) $amens[$row['item_key']] = ['count' => (int)$row['total'], 'mine' => (int)$row['mine'] > 0];
    $stmt->close();
    return $amens;
}

function mc_word_amen(mysqli $conn, int $memberId): ?array
{
    $today = church_now()->format('Y-m-d');
    return mc_amens($conn, $memberId, 'word', [$today])[$today] ?? null;
}

/** Whether members can see this faith lesson, testimony or shared prayer request. */
function mc_fellowship_exists(mysqli $conn, string $type, string $key): bool
{
    [$table, $visible] = ['faith' => ['faith_content', "status='Published' AND (content_date IS NULL OR content_date<='" . church_now()->format('Y-m-d') . "')"],
        'testimony' => ['member_testimonies', "status='Approved'"],
        'request' => ['member_prayer_requests', "share_with='Church' AND on_wall=1 AND status IN ('Praying','Answered')"]][$type];
    return ctype_digit($key) && access_table_exists($conn, $table) && $conn->query("SELECT 1 FROM $table WHERE id=" . (int)$key . " AND $visible LIMIT 1")->num_rows > 0;
}

/** Adds the member's Amen, or takes it back. Null when there is no such item for this member. */
function mc_toggle_amen(mysqli $conn, int $memberId, string $type, string $key): ?array
{
    $exists = match ($type) {
        'word' => $key === church_now()->format('Y-m-d'),
        'prayer' => in_array($key, array_column(mc_prayers($conn), 'key'), true),
        'faith', 'testimony', 'request' => mc_fellowship_exists($conn, $type, $key),
        'summary' => in_array($key, array_map(static fn($s) => (string)$s['id'], mc_service_summaries($conn, $memberId, 200)), true),
        default => false,
    };
    if (!$exists || $memberId <= 0 || !access_table_exists($conn, 'member_amens')) return null;
    $mine = mc_amens($conn, $memberId, $type, [$key])[$key]['mine'];
    $stmt = $conn->prepare($mine ? 'DELETE FROM member_amens WHERE item_type=? AND item_key=? AND member_id=?' : 'INSERT IGNORE INTO member_amens(item_type,item_key,member_id) VALUES(?,?,?)');
    $stmt->bind_param('ssi', $type, $key, $memberId);
    $stmt->execute();
    $stmt->close();
    // Amen to the Word also records the day's reading. Taking the Amen back keeps it.
    if ($type === 'word' && !$mine) mc_mark_word_read($conn, $memberId);
    return mc_amens($conn, $memberId, $type, [$key])[$key];
}

/**
 * Daily Word reading of active members, per zone, over the last $period days.
 * ['from','days' (counted from the first reading ever recorded),'daily' (date => readers),'total','zones' (lowest rate first)].
 * Members without a zone are zone 0.
 */
function mc_reading_by_zone(mysqli $conn, int $period): array
{
    $now = church_now();
    $today = $now->format('Y-m-d');
    $from = $now->modify('-' . ($period - 1) . ' days')->format('Y-m-d');
    $first = $conn->query('SELECT MIN(read_on) FROM member_word_reads')->fetch_row()[0] ?? null;
    $from = max($from, min((string)($first ?? $today), $today));
    $days = (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($today))->days + 1;

    $daily = [];
    for ($i = 0; $i < $days; $i++) $daily[(new DateTimeImmutable($from))->modify("+$i days")->format('Y-m-d')] = 0;
    $result = $conn->query("SELECT r.read_on, COUNT(*) AS readers FROM member_word_reads r JOIN members m ON m.id=r.member_id AND COALESCE(m.status,'Active')='Active' WHERE r.read_on BETWEEN '$from' AND '$today' GROUP BY r.read_on");
    foreach ($result as $row) $daily[$row['read_on']] = (int)$row['readers'];

    $names = [];
    if (access_table_exists($conn, 'church_zones')) {
        $result = $conn->query("SELECT z.id, z.zone_name, z.status, COALESCE(l.full_name,'') AS leader FROM church_zones z LEFT JOIN members l ON l.id=z.leader_member_id");
        foreach ($result as $row) $names[(int)$row['id']] = $row;
    }
    $blank = ['members' => 0, 'today' => 0, 'readers' => 0, 'reads' => 0, 'no_login' => 0];
    $total = $blank;
    $zones = [];
    foreach ($names as $id => $row) if ($row['status'] === 'Active') $zones[$id] = ['id' => $id, 'name' => $row['zone_name'], 'leader' => $row['leader']] + $blank;
    $result = $conn->query("SELECT COALESCE(m.church_zone_id,0) AS zone_id, COUNT(*) AS members, SUM(COALESCE(r.today,0)) AS today, SUM(r.member_id IS NOT NULL) AS readers,
            COALESCE(SUM(r.days_read),0) AS `reads`, SUM(COALESCE(m.user_id,0)=0) AS no_login
        FROM members m LEFT JOIN (SELECT member_id, COUNT(*) AS days_read, MAX(read_on='$today') AS today FROM member_word_reads WHERE read_on BETWEEN '$from' AND '$today' GROUP BY member_id) r ON r.member_id=m.id
        WHERE COALESCE(m.status,'Active')='Active' GROUP BY COALESCE(m.church_zone_id,0)");
    foreach ($result as $row) {
        // A zone that was deleted counts as no zone.
        $id = isset($names[(int)$row['zone_id']]) ? (int)$row['zone_id'] : 0;
        $zones[$id] ??= ['id' => $id, 'name' => $names[$id]['zone_name'] ?? 'No zone', 'leader' => $names[$id]['leader'] ?? ''] + $blank;
        foreach (array_keys($blank) as $key) {
            $zones[$id][$key] += (int)$row[$key];
            $total[$key] += (int)$row[$key];
        }
    }
    foreach ($zones as &$zone) $zone['rate'] = $zone['members'] ? (int)round($zone['reads'] / ($zone['members'] * $days) * 100) : 0;
    unset($zone);
    // Zones without members go last.
    usort($zones, static fn($a, $b) => [$a['members'] === 0, $a['rate'], $a['name']] <=> [$b['members'] === 0, $b['rate'], $b['name']]);
    return compact('from', 'days', 'daily', 'total', 'zones');
}

/** Active members of a zone (0: without one) and their reading since $from, least first. */
function mc_reading_members(mysqli $conn, int $zoneId, string $from): array
{
    $inZone = $zoneId > 0 ? 'm.church_zone_id=?'
        : (access_table_exists($conn, 'church_zones') ? '(?=0 AND NOT EXISTS (SELECT 1 FROM church_zones z WHERE z.id=m.church_zone_id))' : '?=0');
    $stmt = $conn->prepare("SELECT m.full_name, m.member_no, m.phone, COALESCE(m.user_id,0)>0 AS has_login, SUM(r.read_on>=? AND r.read_on<=?) AS days_read, MAX(r.read_on=?) AS read_today, MAX(r.read_on) AS last_read
        FROM members m LEFT JOIN member_word_reads r ON r.member_id=m.id
        WHERE COALESCE(m.status,'Active')='Active' AND $inZone GROUP BY m.id ORDER BY days_read, m.full_name");
    $today = church_now()->format('Y-m-d');
    $stmt->bind_param('sssi', $from, $today, $today, $zoneId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}
