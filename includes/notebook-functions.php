<?php
declare(strict_types=1);

/**
 * A member's private notes, for the website (member/notebook.php) and the app (api/member).
 * Every function takes the member's id and touches only that member's notes.
 * Colours and pins need database/notes_and_word_reading.sql; before that each note gets a colour by its number.
 */

const NB_COLORS = ['yellow' => 'Yellow', 'pink' => 'Pink', 'blue' => 'Blue', 'green' => 'Green', 'orange' => 'Orange', 'purple' => 'Purple'];
const NB_MAX_TEXT = 20000;

function nb_install(mysqli $conn): void
{
    if (access_table_exists($conn, 'member_notebook')) return;
    $conn->query('CREATE TABLE IF NOT EXISTS member_notebook (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, member_id INT NOT NULL, title VARCHAR(180) NOT NULL, note_text LONGTEXT NOT NULL, note_date DATE NOT NULL, color VARCHAR(10) NULL, is_pinned TINYINT(1) NOT NULL DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX(member_id), INDEX(note_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function nb_has_colors(mysqli $conn): bool
{
    static $has = null;
    return $has ??= $conn->query("SHOW COLUMNS FROM member_notebook LIKE 'is_pinned'")->num_rows > 0;
}

/** The member's notes, pinned first, then newest: id, title, text, date, color, pinned. */
function nb_notes(mysqli $conn, int $memberId): array
{
    $extra = nb_has_colors($conn) ? 'color,is_pinned' : 'NULL AS color,0 AS is_pinned';
    $stmt = $conn->prepare("SELECT id,title,note_text,note_date,$extra FROM member_notebook WHERE member_id=? ORDER BY is_pinned DESC,note_date DESC,id DESC");
    $stmt->bind_param('i', $memberId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return array_map(static fn(array $n): array => [
        'id' => (int)$n['id'],
        'title' => (string)$n['title'],
        'text' => (string)$n['note_text'],
        'date' => (string)$n['note_date'],
        'color' => isset(NB_COLORS[(string)$n['color']]) ? $n['color'] : array_keys(NB_COLORS)[(int)$n['id'] % count(NB_COLORS)],
        'pinned' => (int)$n['is_pinned'] === 1,
    ], $rows);
}

function nb_owns(mysqli $conn, int $memberId, int $id): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM member_notebook WHERE id=? AND member_id=?');
    $stmt->bind_param('ii', $id, $memberId);
    $stmt->execute();
    $found = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $found;
}

/** Adds a note, or changes one when $id is given. Throws InvalidArgumentException with a message for the member. */
function nb_save(mysqli $conn, int $memberId, int $id, string $title, string $text, string $date, string $color = ''): int
{
    $title = trim($title);
    $text = trim(str_replace("\r\n", "\n", $text));
    $date = trim($date);
    if ($memberId <= 0) throw new InvalidArgumentException('Your login is not linked to a member record.');
    if ($title === '' || mb_strlen($title) > 180) throw new InvalidArgumentException('Enter a title of up to 180 characters.');
    if ($text === '') throw new InvalidArgumentException('Write your note.');
    if (mb_strlen($text) > NB_MAX_TEXT) throw new InvalidArgumentException('This note is too long. Please split it into two notes.');
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Enter a valid note date.');

    if ($id > 0) {
        if (!nb_owns($conn, $memberId, $id)) throw new InvalidArgumentException('Note was not found.');
        $stmt = $conn->prepare('UPDATE member_notebook SET title=?,note_text=?,note_date=? WHERE id=? AND member_id=?');
        $stmt->bind_param('sssii', $title, $text, $date, $id, $memberId);
    } else {
        $stmt = $conn->prepare('INSERT INTO member_notebook(member_id,title,note_text,note_date) VALUES(?,?,?,?)');
        $stmt->bind_param('isss', $memberId, $title, $text, $date);
    }
    $stmt->execute();
    if ($id <= 0) $id = (int)$conn->insert_id;
    $stmt->close();
    if (isset(NB_COLORS[$color]) && nb_has_colors($conn)) {
        $stmt = $conn->prepare('UPDATE member_notebook SET color=? WHERE id=? AND member_id=?');
        $stmt->bind_param('sii', $color, $id, $memberId);
        $stmt->execute();
        $stmt->close();
    }
    return $id;
}

function nb_delete(mysqli $conn, int $memberId, int $id): bool
{
    $stmt = $conn->prepare('DELETE FROM member_notebook WHERE id=? AND member_id=?');
    $stmt->bind_param('ii', $id, $memberId);
    $stmt->execute();
    $deleted = $stmt->affected_rows > 0;
    $stmt->close();
    return $deleted;
}

/** Pins a note to the top, or takes the pin off. updated_at is kept: pinning is not an edit. */
function nb_toggle_pin(mysqli $conn, int $memberId, int $id): bool
{
    if (!nb_has_colors($conn)) return false;
    $stmt = $conn->prepare('UPDATE member_notebook SET is_pinned=1-is_pinned, updated_at=updated_at WHERE id=? AND member_id=?');
    $stmt->bind_param('ii', $id, $memberId);
    $stmt->execute();
    $done = $stmt->affected_rows > 0;
    $stmt->close();
    return $done;
}
