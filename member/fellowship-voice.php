<?php
declare(strict_types=1);

/** Plays the voice note of a testimony or prayer request (?kind=testimony or request, &id=) to people allowed to hear it. */
require_once __DIR__ . '/../config/config.php';
requireLogin();
require_once __DIR__ . '/../includes/fellowship-functions.php';

$kind = ($_GET['kind'] ?? '') === 'testimony' ? 'testimony' : 'request';
$isLeader = current_user_can($kind === 'testimony' ? 'testimonies.manage' : 'prayer_requests.manage');
if (!$isLeader) require_permission('member.worship.view');
$path = fw_voice_path($conn, current_member_id(), $kind, (int)($_GET['id'] ?? 0), $isLeader);
// Other pages of this visit should not wait while the recording plays.
session_write_close();
if ($path === null) app_error_page(404);
voice_send($path);
