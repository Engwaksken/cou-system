<?php
declare(strict_types=1);

// Opens or downloads the budget document uploaded on an event.
require_once '../config/config.php';
requireLogin();
require_permission('events.view');
require_once __DIR__ . '/budget-functions.php';

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare('SELECT budget_file, budget_file_name FROM events WHERE id = ? LIMIT 1');
$row = null;
if ($stmt) {
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
$stored = basename((string)($row['budget_file'] ?? ''));
$path = event_budget_dir() . '/' . $stored;
if ($stored === '' || !is_file($path)) {
    http_response_code(404);
    echo 'No budget document has been uploaded for this event.';
    exit;
}

$ext = strtolower(pathinfo($stored, PATHINFO_EXTENSION));
$types = [
    'pdf' => 'application/pdf',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'xls' => 'application/vnd.ms-excel',
    'csv' => 'text/csv',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'doc' => 'application/msword',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
];
$inline = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true);
$name = (string)($row['budget_file_name'] ?: ('event-budget.' . $ext));
$ascii = preg_replace('/[^A-Za-z0-9 ._()-]+/', '_', $name) ?: ('event-budget.' . $ext);

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
readfile($path);
