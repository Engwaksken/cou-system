<?php
declare(strict_types=1);

/*
 * Budget documents uploaded on events. Files are kept in uploads/event-budgets, which the web server
 * refuses to serve directly; events/budget.php hands them to signed-in users.
 */

const EVENT_BUDGET_EXTENSIONS = ['pdf', 'xlsx', 'xls', 'csv', 'docx', 'doc', 'jpg', 'jpeg', 'png'];
const EVENT_BUDGET_MAX_BYTES = 10 * 1024 * 1024;

function event_budget_dir(): string
{
    return dirname(__DIR__) . '/uploads/event-budgets';
}

function event_budget_ensure_columns(mysqli $conn): void
{
    $have = [];
    $res = $conn->query('SHOW COLUMNS FROM events');
    while ($res && $row = $res->fetch_assoc()) $have[$row['Field']] = true;
    if (!isset($have['budget_file'])) $conn->query('ALTER TABLE events ADD COLUMN budget_file VARCHAR(255) NULL');
    if (!isset($have['budget_file_name'])) $conn->query('ALTER TABLE events ADD COLUMN budget_file_name VARCHAR(255) NULL');
}

/**
 * Saves an uploaded budget file and returns ['file' => stored name, 'name' => original name],
 * or null when no file was chosen. Throws with a message for the user when the file is not accepted.
 */
function event_budget_store_upload(?array $file): ?array
{
    if (!$file || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('The budget file is too large. The limit is 10 MB.');
    if ($error !== UPLOAD_ERR_OK) throw new RuntimeException('The budget file did not upload. Please try again.');
    if ((int)$file['size'] > EVENT_BUDGET_MAX_BYTES) throw new RuntimeException('The budget file is too large. The limit is 10 MB.');
    $original = basename((string)($file['name'] ?? 'budget'));
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!in_array($ext, EVENT_BUDGET_EXTENSIONS, true)) {
        throw new RuntimeException('Upload the budget as PDF, Excel (xlsx/xls), CSV, Word (docx/doc) or an image (jpg/png).');
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp)) throw new RuntimeException('Invalid budget upload.');

    $dir = event_budget_dir();
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) throw new RuntimeException('Could not create the budget upload folder.');
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    $stored = 'budget_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($tmp, $dir . '/' . $stored)) throw new RuntimeException('Could not save the budget file.');
    $original = preg_replace('/[^\pL\pN ._()-]+/u', '_', $original) ?: ('budget.' . $ext);
    return ['file' => $stored, 'name' => substr($original, 0, 255)];
}

/** Puts $upload on the event (null clears it) and deletes the file it replaces. */
function event_budget_attach(mysqli $conn, int $eventId, ?array $upload, ?string $oldFile): void
{
    $file = $upload['file'] ?? null;
    $name = $upload['name'] ?? null;
    $stmt = $conn->prepare('UPDATE events SET budget_file = ?, budget_file_name = ? WHERE id = ?');
    if (!$stmt) throw new RuntimeException($conn->error);
    $stmt->bind_param('ssi', $file, $name, $eventId);
    $stmt->execute();
    $stmt->close();
    if ($oldFile && $oldFile !== $file) event_budget_delete_file($oldFile);
}

function event_budget_delete_file(?string $stored): void
{
    $stored = basename((string)$stored);
    if ($stored === '' || !preg_match('/^budget_[A-Za-z0-9_]+\.[a-z]+$/', $stored)) return;
    $path = event_budget_dir() . '/' . $stored;
    if (is_file($path)) @unlink($path);
}
