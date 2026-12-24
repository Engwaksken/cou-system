<?php
declare(strict_types=1);

/** Adds or takes back the member's Amen on the Word for today, a prayer or a service summary. Returns JSON. */
require_once __DIR__ . '/../config/config.php';
requireLogin();
require_once __DIR__ . '/../includes/member-content-functions.php';
require_once __DIR__ . '/../includes/member-feed.php';

header('Content-Type: application/json; charset=utf-8');
$fail = static function (int $code, string $message): never {
    http_response_code($code);
    exit(json_encode(['success' => false, 'message' => $message]));
};
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $fail(405, 'Method not allowed.');
if (current_member_id() <= 0) $fail(403, 'Only members can say Amen here.');
if (!member_csrf_ok()) $fail(403, 'This page has been open for a long time. Refresh it and try again.');
$amen = mc_toggle_amen($conn, current_member_id(), (string)($_POST['type'] ?? ''), (string)($_POST['key'] ?? ''));
if ($amen === null) $fail(404, 'That is no longer available.');
echo json_encode(['success' => true] + $amen);
