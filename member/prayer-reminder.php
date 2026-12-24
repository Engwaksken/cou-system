<?php
declare(strict_types=1);

/** The prayer time popup: GET says whether it is time to pray, POST answer=done|snooze records the member's answer. JSON. */
require_once __DIR__ . '/../config/config.php';
requireLogin();
require_once __DIR__ . '/../includes/member-content-functions.php';
require_once __DIR__ . '/../includes/member-feed.php';
require_once __DIR__ . '/../includes/prayer-reminders.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$fail = static function (int $code, string $message): never {
    http_response_code($code);
    exit(json_encode(['success' => false, 'message' => $message]));
};
$memberId = current_member_id();
if ($memberId <= 0 || !pr_ready($conn)) $fail(404, 'Prayer reminders are not available.');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!member_csrf_ok()) $fail(403, 'This page has been open for a long time. Refresh it and try again.');
    $answer = (string)($_POST['answer'] ?? '');
    if (!in_array($answer, ['done', 'snooze'], true)) $fail(422, 'Unknown answer.');
    pr_answer($conn, $memberId, $answer);
}
echo json_encode(['success' => true, 'reminder' => pr_status($conn, $memberId)]);
