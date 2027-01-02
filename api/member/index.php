<?php
declare(strict_types=1);

/**
 * Member mobile app API. Call as api/member/?action=<name>.
 * Every active website user can sign in with a member number, pledge number, username or email and their
 * website password. Plain members go straight in; anyone else (leaders, staff, admins, and logins without a
 * member record) then enters a code emailed to them. Send "Authorization: Bearer <token>" on every other request.
 * Members can only read their own records and published church content; users without a member record
 * (member_id 0) read the published content only.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/member-content-functions.php';
require_once __DIR__ . '/../../includes/fellowship-functions.php';
require_once __DIR__ . '/../../includes/family-church-functions.php';
require_once __DIR__ . '/../../includes/prayer-reminders.php';
require_once __DIR__ . '/../../includes/notebook-functions.php';
require_once __DIR__ . '/../../includes/member-login.php';
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/../../includes/site-background.php';
require_once __DIR__ . '/../../includes/member-fields.php';
require_once __DIR__ . '/../../includes/pledge-types.php';
require_once __DIR__ . '/../../includes/member-notify.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn->set_charset('utf8mb4');
$action = (string)($_GET['action'] ?? '');

try {
    if (!mapi_table($conn, 'member_api_tokens') || !mapi_table($conn, 'member_api_login_attempts')) {
        mapi_fail(503, 'The member app is not set up yet. Please contact the church office.');
    }

    switch ($action) {
        case 'login':           mapi_action_login($conn); break;
        case 'verify_login_code': mapi_action_verify_login_code($conn); break;
        case 'resend_login_code': mapi_action_resend_login_code($conn); break;
        case 'logout':          mapi_action_logout($conn); break;
        case 'branding':        mapi_action_branding($conn); break;
        case 'me':              mapi_action_me($conn); break;
        case 'change_password': mapi_action_change_password($conn); break;
        case 'forgot_password': mapi_action_forgot_password($conn); break;
        case 'reset_password':  mapi_action_reset_password($conn); break;
        case 'notification_settings':        mapi_action_notification_settings($conn); break;
        case 'update_notification_settings': mapi_action_update_notification_settings($conn); break;
        case 'register_device': mapi_action_register_device($conn); break;
        case 'notifications':   mapi_action_notifications($conn); break;
        case 'mark_notifications_read': mapi_action_mark_notifications_read($conn); break;
        case 'zones':           mapi_action_zones($conn); break;
        case 'update_profile':  mapi_action_update_profile($conn); break;
        case 'update_photo':    mapi_action_update_photo($conn); break;
        case 'dashboard':       mapi_action_dashboard($conn); break;
        case 'prayers':         mapi_action_prayers($conn); break;
        case 'prayer_reminder': mapi_action_prayer_reminder($conn); break;
        case 'amen':            mapi_action_amen($conn); break;
        case 'notes':           mapi_action_notes($conn); break;
        case 'save_note':       mapi_action_save_note($conn); break;
        case 'pin_note':        mapi_action_pin_note($conn); break;
        case 'delete_note':     mapi_action_delete_note($conn); break;
        case 'mark_word_read':  mapi_action_mark_word_read($conn); break;
        case 'daily_word':      mapi_action_daily_word($conn); break;
        case 'service_summaries': mapi_action_service_summaries($conn); break;
        case 'grow':            mapi_action_grow($conn); break;
        case 'fellowship':      mapi_action_fellowship($conn); break;
        case 'fellowship_voice': mapi_action_fellowship_voice($conn); break;
        case 'family_church':   mapi_action_family_church($conn); break;
        case 'send_fellowship': mapi_action_send_fellowship($conn); break;
        case 'set_fellowship':  mapi_action_set_fellowship($conn); break;
        case 'giving':          mapi_action_giving($conn); break;
        case 'pledges':         mapi_action_pledges($conn); break;
        case 'announcements':   mapi_action_announcements($conn); break;
        case 'programs':        mapi_action_programs($conn); break;
        case 'order_of_service': mapi_action_order_of_service($conn); break;
        case 'hymns':           mapi_action_hymns($conn); break;
        case 'hymn':            mapi_action_hymn($conn); break;
        case 'hymn_texts':      mapi_action_hymn_texts($conn); break;
        case 'tips':            mapi_action_tips($conn); break;
        default:                mapi_fail(404, 'Unknown action.');
    }
} catch (Throwable $e) {
    error_log('[Member API] ' . $action . ': ' . $e->getMessage());
    mapi_fail(500, 'Something went wrong. Please try again.');
}

/* ------------------------------------------------------------------ account */

function mapi_action_login(mysqli $conn): never
{
    mapi_require_method('POST');
    $input = mapi_input();
    $identifier = mapi_str($input, 'identifier', 190);
    $password = (string)($input['password'] ?? '');
    $device = mapi_str($input, 'device_name', 120);
    if ($identifier === '' || $password === '') mapi_fail(422, 'Enter your member number, pledge number, username or email, and your password.');

    $key = mb_substr(mb_strtolower($identifier), 0, 80);
    if (mapi_is_locked($conn, $key)) mapi_fail(429, 'Too many failed attempts. Please wait ' . MAPI_LOCK_MINUTES . ' minutes and try again.');

    $match = login_match($conn, $identifier, $password);
    if (!$match['user']) {
        mapi_record_failure($conn, $key);
        mapi_fail(401, $match['message'] ?? 'The sign-in details or password are incorrect.');
    }
    $userId = (int)$match['user']['id'];
    $memberId = mapi_member_id_for_user($conn, $userId);
    $role = (string)(mapi_row($conn, 'SELECT role FROM users WHERE id=? LIMIT 1', 'i', [$userId])['role'] ?? '');
    // A deactivated member does not come back in as a user without a member record.
    if ($memberId <= 0 && !mapi_has_other_role($role) && mapi_row($conn, 'SELECT id FROM members WHERE user_id=? LIMIT 1', 'i', [$userId])) {
        mapi_fail(403, 'Your membership is not active. Please contact the church office.');
    }
    // Versions of the app without the "Create your password" page would leave the member stuck.
    if ($match['default'] && empty($input['can_create_password'])) {
        mapi_fail(403, 'This is your first sign-in. Please update the app, or sign in on the church website to create your password.');
    }
    mapi_clear_failures($conn, $key);

    if ($memberId > 0 && str_starts_with($password, 'Change@')) {
        $memberNo = (string)(mapi_row($conn, 'SELECT member_no FROM members WHERE id=? LIMIT 1', 'i', [$memberId])['member_no'] ?? '');
        $base = 'Change@' . preg_replace('/\D+/', '', $memberNo);
        if (in_array($password, [$base, $base . '@1234', $base . '1234'], true)) {
            mapi_fail(403, 'For your security, your starting password has been retired. Use "Forgot password" on the church website to choose a new one, or contact the church office.');
        }
    }

    if ($match['default']) login_require_change($conn, $userId);
    // Plain members sign straight in; everyone else confirms with an emailed code, as on the website.
    if ($memberId <= 0 || mapi_has_other_role($role)) {
        $pending = mapi_start_login_code($conn, $userId, $memberId, $device);
        mapi_ok([
            'requires_code' => true,
            'challenge' => $pending['challenge'],
            'masked_email' => $pending['masked_email'],
            'expires_in_minutes' => MAPI_LOGIN_CODE_MINUTES,
            'message' => 'We emailed a 6-digit sign-in code to ' . $pending['masked_email'] . '. It expires in ' . MAPI_LOGIN_CODE_MINUTES . ' minutes.',
        ]);
    }
    mapi_signed_in($conn, $userId, $memberId, $device, $match['default'] && login_needs_phone($conn, $userId, $password));
}

/** Issues a token and replies with it and the member's profile. */
function mapi_signed_in(mysqli $conn, int $userId, int $memberId, string $device, bool $confirmPhone = false): never
{
    $token = mapi_issue_token($conn, $userId, $memberId, $device);
    mapi_ok([
        'token' => $token,
        'must_change_password' => login_must_change($conn, $userId),
        // The app asks for the phone number on file together with the new password.
        'confirm_phone' => $confirmPhone,
        'expires_in_days' => MAPI_TOKEN_DAYS,
        'member' => mapi_profile($conn, $userId, $memberId),
        'account' => mapi_account($conn, $userId, $memberId),
    ]);
}

/** Public branding used before sign-in. */
function mapi_action_branding(mysqli $conn): never
{
    $logo = mapi_setting($conn, 'site_logo', mapi_setting($conn, 'logo', ''));
    if ($logo !== '' && !preg_match('#^https?://#i', $logo) && defined('BASE_URL')) $logo = rtrim(BASE_URL, '/') . '/' . ltrim($logo, '/');
    mapi_ok(['church' => [
        'name' => mapi_setting($conn, 'site_name', 'Rongoro COU'),
        'subtitle' => mapi_setting($conn, 'site_subtitle', ''),
        'logo_url' => $logo,
        'background_url' => site_background_url('app'),
        'background_fade' => site_background_fade(),
    ]]);
}

/** Second step of a sign-in for anyone who is not a plain member: the emailed code. */
function mapi_action_verify_login_code(mysqli $conn): never
{
    mapi_require_method('POST');
    $input = mapi_input();
    $challenge = strtolower(mapi_str($input, 'challenge', 64));
    $code = preg_replace('/\D+/', '', mapi_str($input, 'code', 12)) ?? '';
    $pending = mapi_find_login_code($conn, $challenge);
    if (!$pending) mapi_fail(410, 'This sign-in has expired. Please sign in again.');
    if (strlen($code) !== 6) mapi_fail(422, 'Enter the 6-digit code from the email.');
    $id = (int)$pending['id'];
    if (!password_verify($code, (string)$pending['code_hash'])) {
        $stmt = $conn->prepare('UPDATE member_api_login_codes SET attempts=attempts+1 WHERE id=?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        $left = MAPI_LOGIN_CODE_MAX_TRIES - (int)$pending['attempts'] - 1;
        if ($left <= 0) mapi_fail(410, 'Too many incorrect codes. Please sign in again.');
        mapi_fail(422, "Incorrect code. $left attempt(s) remaining.");
    }
    $stmt = $conn->prepare('UPDATE member_api_login_codes SET used_at=NOW() WHERE id=?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    mapi_signed_in($conn, (int)$pending['user_id'], (int)$pending['member_id'], (string)($pending['device_name'] ?? ''));
}

/** Emails a new code for a pending sign-in (at most once a minute). */
function mapi_action_resend_login_code(mysqli $conn): never
{
    mapi_require_method('POST');
    $challenge = strtolower(mapi_str(mapi_input(), 'challenge', 64));
    $pending = mapi_find_login_code($conn, $challenge);
    if (!$pending) mapi_fail(410, 'This sign-in has expired. Please sign in again.');
    $wait = 60 - (time() - strtotime((string)$pending['last_sent_at']));
    if ($wait > 0) mapi_fail(429, "Please wait $wait seconds before asking for another code.");
    $contact = mapi_login_code_contact($conn, (int)$pending['user_id'], (int)$pending['member_id']);
    if ($contact['email'] === '') mapi_fail(422, 'Your account needs an email address for the sign-in code. Please ask the church office to add one.');
    $code = (string)random_int(100000, 999999);
    if (!mapi_send_login_code($conn, $contact, $code)) mapi_fail(502, 'The sign-in code could not be emailed. Please try again later.');
    $hash = password_hash($code, PASSWORD_DEFAULT);
    $expires = date('Y-m-d H:i:s', time() + MAPI_LOGIN_CODE_MINUTES * 60);
    $id = (int)$pending['id'];
    $stmt = $conn->prepare('UPDATE member_api_login_codes SET code_hash=?, attempts=0, last_sent_at=NOW(), expires_at=? WHERE id=?');
    $stmt->bind_param('ssi', $hash, $expires, $id);
    $stmt->execute();
    $stmt->close();
    mapi_ok(['message' => 'A new code was sent to ' . mapi_mask_email($contact['email']) . '.']);
}

function mapi_action_logout(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    $stmt = $conn->prepare('UPDATE member_api_tokens SET revoked_at=NOW() WHERE id=?');
    $stmt->bind_param('i', $auth['token_id']);
    $stmt->execute();
    $stmt->close();
    // This phone stops getting push notifications.
    if (mapi_table($conn, 'member_push_devices')) mn_exec($conn, 'DELETE FROM member_push_devices WHERE api_token_id=?', 'i', [$auth['token_id']]);
    mapi_ok(['message' => 'Signed out.']);
}

function mapi_action_me(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    $logo = mapi_setting($conn, 'site_logo', mapi_setting($conn, 'logo', ''));
    if ($logo !== '' && !preg_match('#^https?://#i', $logo) && defined('BASE_URL')) $logo = rtrim(BASE_URL, '/') . '/' . ltrim($logo, '/');
    mapi_ok([
        'member' => mapi_profile($conn, $auth['user_id'], $auth['member_id']),
        'account' => mapi_account($conn, $auth['user_id'], $auth['member_id']),
        'church' => ['name' => mapi_setting($conn, 'site_name', 'Rongoro COU'), 'logo_url' => $logo],
    ]);
}

function mapi_action_change_password(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    $input = mapi_input();
    $current = (string)($input['current_password'] ?? '');
    $new = (string)($input['new_password'] ?? '');
    $confirm = (string)($input['confirm_password'] ?? '');
    $user = mapi_row($conn, 'SELECT password FROM users WHERE id=? LIMIT 1', 'i', [$auth['user_id']]);
    $phoneKey = login_phone_key($auth['user_id']);
    $needsPhone = login_needs_phone($conn, $auth['user_id'], $current);
    if ($needsPhone && mapi_str($input, 'phone', 40) === '') {
        mapi_fail(422, 'Enter the phone number the church has for you. If the app does not ask for it, update the app or create your password on the church website.');
    }
    if ($needsPhone && mapi_is_locked($conn, $phoneKey)) mapi_fail(429, 'Too many failed attempts. Please wait ' . MAPI_LOCK_MINUTES . ' minutes and try again.');
    $errors = mapi_password_errors(login_is_current_password($conn, $auth['user_id'], $current), $new, $confirm, (string)($user['password'] ?? ''));
    if ($errors) mapi_fail(422, implode(' ', $errors));
    if ($needsPhone) {
        if (!login_phone_matches($conn, $auth['user_id'], mapi_str($input, 'phone', 40))) {
            mapi_record_failure($conn, $phoneKey);
            mapi_fail(422, LOGIN_PHONE_MISMATCH);
        }
        mapi_clear_failures($conn, $phoneKey);
    }

    $hash = password_hash($new, PASSWORD_DEFAULT);
    $stmt = $conn->prepare('UPDATE users SET password=? WHERE id=?');
    $stmt->bind_param('si', $hash, $auth['user_id']);
    $stmt->execute();
    $stmt->close();
    try {
        $stmt = $conn->prepare('UPDATE users SET must_change_password=0 WHERE id=?');
        $stmt->bind_param('i', $auth['user_id']);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // Older database without the column.
    }
    // Sign out the member's other devices; this one stays signed in.
    $stmt = $conn->prepare('UPDATE member_api_tokens SET revoked_at=NOW() WHERE user_id=? AND id<>? AND revoked_at IS NULL');
    $stmt->bind_param('ii', $auth['user_id'], $auth['token_id']);
    $stmt->execute();
    $stmt->close();
    mapi_ok(['message' => 'Your password was changed. Use it for the app and the website.']);
}

/**
 * Sends a 6-digit reset code to the phone and email on file for a member number, pledge number, username or email.
 * The reply is the same whether or not it matched, so it cannot be used to find valid accounts.
 */
function mapi_action_forgot_password(mysqli $conn): never
{
    mapi_require_method('POST');
    if (!mapi_table($conn, 'member_api_password_resets')) mapi_fail(503, 'Password reset is not set up yet. Please contact the church office.');
    $identifier = mapi_str(mapi_input(), 'identifier', 190);
    if ($identifier === '') mapi_fail(422, 'Enter your member number, pledge number, username or email.');

    $key = mb_substr(mb_strtolower($identifier), 0, 80);
    $ip = mapi_client_ip();
    $since = date('Y-m-d H:i:s', time() - 3600);
    $byIdentifier = mapi_row($conn, 'SELECT COUNT(*) c FROM member_api_password_resets WHERE identifier=? AND created_at>=?', 'ss', [$key, $since]);
    $byIp = mapi_row($conn, 'SELECT COUNT(*) c FROM member_api_password_resets WHERE ip_address=? AND created_at>=?', 'ss', [$ip, $since]);
    if ((int)$byIdentifier['c'] >= MAPI_RESET_MAX_REQUESTS || (int)$byIp['c'] >= MAPI_RESET_MAX_REQUESTS_PER_IP) {
        mapi_fail(429, 'Too many reset requests. Please wait an hour and try again, or contact the church office.');
    }

    $account = mapi_find_account($conn, $identifier);
    $userId = $account ? (int)$account['user_id'] : null;
    $code = (string)random_int(100000, 999999);
    $codeHash = $account ? password_hash($code, PASSWORD_DEFAULT) : null;
    $now = date('Y-m-d H:i:s');
    $expires = date('Y-m-d H:i:s', time() + MAPI_RESET_CODE_MINUTES * 60);
    if ($account) {
        // Only the newest code works.
        $stmt = $conn->prepare('UPDATE member_api_password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }
    $stmt = $conn->prepare('INSERT INTO member_api_password_resets (identifier, ip_address, user_id, code_hash, created_at, expires_at) VALUES (?,?,?,?,?,?)');
    $stmt->bind_param('ssisss', $key, $ip, $userId, $codeHash, $now, $expires);
    $stmt->execute();
    $stmt->close();
    // Keep the table small: requests older than a day no longer matter.
    $conn->query('DELETE FROM member_api_password_resets WHERE created_at < NOW() - INTERVAL 1 DAY');

    if ($account) {
        $contacts = mapi_reset_contacts($conn, (int)$account['member_id'], $userId);
        if (!mapi_send_reset_code($conn, $contacts, $code)) {
            error_log('[Member API] forgot_password: no reset code could be sent for user ' . $userId);
        }
    }
    mapi_ok([
        'message' => 'If these details belong to an active account with a phone number or email on file, a 6-digit code has been sent. '
            . 'It expires in ' . MAPI_RESET_CODE_MINUTES . ' minutes. If nothing arrives, contact the church office.',
        'expires_in_minutes' => MAPI_RESET_CODE_MINUTES,
    ]);
}

/** Sets a new password with a code from forgot_password, and signs the account out of the app everywhere. */
function mapi_action_reset_password(mysqli $conn): never
{
    mapi_require_method('POST');
    if (!mapi_table($conn, 'member_api_password_resets')) mapi_fail(503, 'Password reset is not set up yet. Please contact the church office.');
    $input = mapi_input();
    $identifier = mapi_str($input, 'identifier', 190);
    $code = mapi_str($input, 'code', 10);
    $new = (string)($input['new_password'] ?? '');
    $confirm = (string)($input['confirm_password'] ?? '');
    if ($identifier === '' || $code === '') mapi_fail(422, 'Enter your sign-in details and the code you received.');

    $key = mb_substr(mb_strtolower($identifier), 0, 80);
    if (mapi_is_locked($conn, $key)) mapi_fail(429, 'Too many failed attempts. Please wait ' . MAPI_LOCK_MINUTES . ' minutes and try again.');

    $account = mapi_find_account($conn, $identifier);
    $reset = $account ? mapi_row(
        $conn,
        'SELECT id, code_hash FROM member_api_password_resets
         WHERE user_id=? AND used_at IS NULL AND expires_at>NOW() AND attempts<? AND code_hash IS NOT NULL
         ORDER BY id DESC LIMIT 1',
        'ii',
        [(int)$account['user_id'], MAPI_RESET_MAX_TRIES]
    ) : null;
    if (!$reset || !preg_match('/^\d{6}$/', $code) || !password_verify($code, (string)$reset['code_hash'])) {
        if ($reset) {
            $stmt = $conn->prepare('UPDATE member_api_password_resets SET attempts=attempts+1 WHERE id=?');
            $stmt->bind_param('i', $reset['id']);
            $stmt->execute();
            $stmt->close();
        }
        mapi_record_failure($conn, $key);
        mapi_fail(422, 'The code is incorrect or has expired. Check the code or request a new one.');
    }

    $userId = (int)$account['user_id'];
    $errors = mapi_new_password_errors($new, $confirm, (string)$account['password']);
    if ($errors) mapi_fail(422, implode(' ', $errors));

    $hash = password_hash($new, PASSWORD_DEFAULT);
    $stmt = $conn->prepare('UPDATE users SET password=? WHERE id=?');
    $stmt->bind_param('si', $hash, $userId);
    $stmt->execute();
    $stmt->close();
    try {
        $stmt = $conn->prepare('UPDATE users SET must_change_password=0 WHERE id=?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // Older database without the column.
    }
    $stmt = $conn->prepare('UPDATE member_api_password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
    // Anyone who knew the old password is signed out of the app.
    $stmt = $conn->prepare('UPDATE member_api_tokens SET revoked_at=NOW() WHERE user_id=? AND revoked_at IS NULL');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
    mapi_clear_failures($conn, $key);
    mapi_ok(['message' => 'Your password was reset. Use it for the app and the website.']);
}

/* ------------------------------------------------------------------ notifications */

function mapi_require_notifications(mysqli $conn): void
{
    if (!mn_ready($conn)) mapi_fail(503, 'Notifications are not set up yet. Please contact the church office.');
}

/** The member's choices per category, and which channels can reach them. */
function mapi_action_notification_settings(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    mapi_require_member($auth, 'Notification settings are for member accounts.');
    mapi_require_notifications($conn);
    $prefs = mn_prefs($conn, $auth['member_id']);
    $categories = [];
    foreach (mn_categories() as $key => $c) {
        $categories[] = ['key' => $key, 'label' => $c['label'], 'description' => $c['description'], 'channels' => $c['channels'] ?? MN_CHANNELS] + $prefs[$key];
    }
    mapi_ok([
        'categories' => $categories,
        'channels' => mn_channels($conn, $auth['member_id']),
        'prayer' => pr_ready($conn) ? array_intersect_key(pr_settings($conn, $auth['member_id']), ['popup' => 1, 'times' => 1, 'days' => 1]) : null,
    ]);
}

function mapi_action_update_notification_settings(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    mapi_require_member($auth, 'Notification settings are for member accounts.');
    mapi_require_notifications($conn);
    $input = mapi_input();
    $settings = $input['settings'] ?? null;
    $prayer = $input['prayer'] ?? null;
    if (!is_array($settings) && !is_array($prayer)) mapi_fail(422, 'No settings were sent.');
    if (is_array($prayer)) {
        if (!pr_ready($conn)) mapi_fail(503, 'Prayer reminders are not set up yet. Please contact the church office.');
        $error = pr_save($conn, $auth['member_id'], $prayer['popup'] ?? false, $prayer['times'] ?? null, $prayer['days'] ?? null);
        if ($error) mapi_fail(422, $error);
    }
    if (is_array($settings)) mn_save_prefs($conn, $auth['member_id'], $settings);
    mapi_ok(['message' => 'Your notification settings were saved.']);
}

/** Saves this phone's push token so it can receive notifications while signed in. */
function mapi_action_register_device(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    if ($auth['member_id'] <= 0) mapi_ok(['message' => 'Push notifications are sent to member accounts.']);
    mapi_require_notifications($conn);
    $input = mapi_input();
    $token = mapi_str($input, 'fcm_token', 255);
    $platform = mapi_str($input, 'platform', 20);
    if ($token === '' || !preg_match('/^[A-Za-z0-9_:\-]+$/', $token)) mapi_fail(422, 'Invalid push token.');
    mn_exec($conn, 'INSERT INTO member_push_devices (member_id, user_id, api_token_id, fcm_token, platform, last_seen_at) VALUES (?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE member_id=VALUES(member_id), user_id=VALUES(user_id), api_token_id=VALUES(api_token_id), platform=VALUES(platform), last_seen_at=NOW()',
        'iiiss', [$auth['member_id'], $auth['user_id'], $auth['token_id'], $token, $platform]);
    mapi_ok(['message' => 'This phone will get push notifications.']);
}

/** The member's latest notifications, newest first. */
function mapi_action_notifications(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    if ($auth['member_id'] <= 0) mapi_ok(['items' => [], 'unread' => 0]);
    mapi_require_notifications($conn);
    $items = mapi_rows($conn, "SELECT id, category, title, body, created_at, read_at FROM member_notifications
        WHERE member_id=? AND ref_key NOT LIKE 'tithe:%' AND ref_key NOT LIKE 'thanksgiving:%' AND category<>'prayer' ORDER BY id DESC LIMIT 100", 'i', [$auth['member_id']]);
    $unread = 0;
    foreach ($items as &$n) {
        $n['id'] = (int)$n['id'];
        if ($n['read_at'] === null) $unread++;
    }
    unset($n);
    mapi_ok(['items' => $items, 'unread' => $unread]);
}

function mapi_action_mark_notifications_read(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    if ($auth['member_id'] <= 0) mapi_ok(['message' => 'Marked as read.']);
    mapi_require_notifications($conn);
    mn_exec($conn, 'UPDATE member_notifications SET read_at=NOW() WHERE member_id=? AND read_at IS NULL', 'i', [$auth['member_id']]);
    mapi_ok(['message' => 'Marked as read.']);
}

/** Church zones a member can choose on their profile. */
function mapi_action_zones(mysqli $conn): never
{
    mapi_auth($conn);
    $source = mapi_zone_source($conn);
    if (!$source) mapi_ok(['items' => []]);
    [$table, $nameCol] = $source;
    $items = mapi_rows($conn, "SELECT id, `$nameCol` AS name FROM `$table` ORDER BY `$nameCol`");
    foreach ($items as &$item) $item['id'] = (int)$item['id'];
    unset($item);
    mapi_ok(['items' => $items]);
}

/** Contact details and church zone, with the same rules as the web portal (member/profile.php). */
function mapi_action_update_profile(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    mapi_require_member($auth, 'Your details are managed on the church website.');
    $input = mapi_input();
    $email = mb_strtolower(mapi_str($input, 'email', 120));
    $phone = mapi_str($input, 'phone', 25);
    $service = member_service_name(mapi_str($input, 'service_attended', 120));
    $zoneId = (int)($input['church_zone_id'] ?? 0);
    $zoneId = $zoneId > 0 ? $zoneId : null;

    $errors = [];
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address.';
    if ($phone === '') $errors[] = 'Phone number is required.';
    elseif (!preg_match('/^[0-9+\-\s()]{7,25}$/', $phone)) $errors[] = 'Enter a valid phone number.';
    $source = mapi_zone_source($conn);
    if ($zoneId !== null && $source) {
        [$table] = $source;
        if (!mapi_row($conn, "SELECT id FROM `$table` WHERE id=? LIMIT 1", 'i', [$zoneId])) $errors[] = 'The selected church zone is invalid.';
    }
    if ($email !== '' && mapi_row($conn, 'SELECT id FROM users WHERE email=? AND id<>? LIMIT 1', 'si', [$email, $auth['user_id']])) {
        $errors[] = 'That email address is already being used by another account.';
    }
    if ($errors) mapi_fail(422, implode(' ', $errors));

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('UPDATE users SET email=?, phone=? WHERE id=?');
        $stmt->bind_param('ssi', $email, $phone, $auth['user_id']);
        $stmt->execute();
        $stmt->close();

        $sets = [];
        $types = '';
        $values = [];
        foreach (['email' => ['s', $email], 'phone' => ['s', $phone], 'church_zone_id' => ['i', $zoneId], 'service_attended' => ['s', $service !== '' ? $service : null]] as $col => [$type, $value]) {
            if (!mapi_column($conn, 'members', $col)) continue;
            $sets[] = "`$col`=?";
            $types .= $type;
            $values[] = $value;
        }
        if ($sets) {
            $types .= 'i';
            $values[] = $auth['member_id'];
            $stmt = $conn->prepare('UPDATE members SET ' . implode(', ', $sets) . ' WHERE id=?');
            $stmt->bind_param($types, ...$values);
            $stmt->execute();
            $stmt->close();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    mapi_ok(['message' => 'Your profile was updated.', 'member' => mapi_member_profile($conn, $auth['member_id'])]);
}

/** Profile photo upload (multipart field "photo"), with the same rules as the web portal. */
function mapi_action_update_photo(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    mapi_require_member($auth, 'Profile photos are for member accounts.');
    if (!mapi_column($conn, 'members', 'photo')) mapi_fail(422, 'Profile photos are not available.');
    $photo = $_FILES['photo'] ?? null;
    if (!is_array($photo) || ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $tooLarge = in_array($photo['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        mapi_fail(422, $tooLarge ? 'The selected photo is too large.' : 'Select a profile photo to upload.');
    }
    if ((int)($photo['size'] ?? 0) > 5 * 1024 * 1024) mapi_fail(422, 'The profile photo must not exceed 5 MB.');
    $tmp = (string)($photo['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) mapi_fail(422, 'The uploaded photo is invalid.');

    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if (!isset($allowed[$mime])) mapi_fail(422, 'Upload a JPG, PNG, or WEBP profile photo.');
    if (@getimagesize($tmp) === false) mapi_fail(422, 'The selected file is not a valid image.');

    $dir = __DIR__ . '/../../assets/uploads/members';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Cannot create ' . $dir);
    $file = sprintf('member_%d_%s.%s', $auth['member_id'], bin2hex(random_bytes(12)), $allowed[$mime]);
    $relative = 'assets/uploads/members/' . $file;
    if (!move_uploaded_file($tmp, $dir . '/' . $file)) throw new RuntimeException('Cannot save the uploaded photo.');

    $old = trim((string)(mapi_row($conn, 'SELECT photo FROM members WHERE id=?', 'i', [$auth['member_id']])['photo'] ?? ''));
    $stmt = $conn->prepare('UPDATE members SET photo=? WHERE id=?');
    $stmt->bind_param('si', $relative, $auth['member_id']);
    $stmt->execute();
    $stmt->close();

    // Remove the previous member-uploaded photo, never anything outside the members upload folder.
    if ($old !== '' && str_starts_with($old, 'assets/uploads/members/')) {
        $oldPath = realpath(__DIR__ . '/../../' . $old);
        $root = realpath($dir);
        if ($oldPath !== false && $root !== false && str_starts_with($oldPath, $root) && is_file($oldPath)) @unlink($oldPath);
    }
    mapi_ok(['message' => 'Your profile photo was updated.', 'member' => mapi_member_profile($conn, $auth['member_id'])]);
}

/* ------------------------------------------------------------------ home */

function mapi_action_dashboard(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    $memberId = $auth['member_id'];
    $pledges = ['total_pledged' => 0.0, 'total_paid' => 0.0, 'balance' => 0.0, 'open' => 0];
    if ($memberId > 0 && mapi_table($conn, 'pledges')) {
        $row = mapi_row($conn, "SELECT COALESCE(SUM(amount_pledged),0) pledged, COALESCE(SUM(amount_paid),0) paid,
                SUM(status IN ('Pending','Partial')) open_count
            FROM pledges WHERE member_id=? AND status<>'Cancelled'", 'i', [$memberId]);
        $pledges = ['total_pledged' => (float)$row['pledged'], 'total_paid' => (float)$row['paid'],
            'balance' => max(0, (float)$row['pledged'] - (float)$row['paid']), 'open' => (int)$row['open_count']];
    }
    mapi_ok([
        'member' => mapi_profile($conn, $auth['user_id'], $memberId),
        'verses' => mc_dashboard_verses($conn, 3),
        'word_reading' => mc_word_reading($conn, $memberId),
        'word_amen' => mc_word_amen($conn, $memberId),
        'prayer' => mc_prayer_now($conn),
        'devotional' => fw_today_devotional($conn, $memberId),
        'service_summary' => mapi_summaries($conn, $memberId, 1)[0] ?? null,
        'pledges' => $pledges,
        'announcements' => array_slice(mapi_published_announcements($conn, $memberId), 0, 3),
        'programs' => array_slice(mapi_upcoming_programs($conn, $memberId), 0, 3),
    ]);
}

/** The Word for today and recent verses. */
function mapi_action_daily_word(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    $verses = mc_dashboard_verses($conn, 31);
    mapi_ok(['today' => $verses[0] ?? null, 'items' => array_slice($verses, 1), 'reading' => mc_word_reading($conn, $auth['member_id']),
        'amen' => mc_word_amen($conn, $auth['member_id'])]);
}

/** The member has read the Word for today. */
function mapi_action_mark_word_read(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    mapi_require_member($auth);
    if (!mc_mark_word_read($conn, $auth['member_id'])) mapi_fail(503, 'Reading days are not set up yet. Please contact the church office.');
    mapi_ok(['reading' => mc_word_reading($conn, $auth['member_id'])]);
}

/** What was taught at recent services. */
function mapi_action_service_summaries(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    mapi_ok(['items' => mapi_summaries($conn, $auth['member_id'], 50)]);
}

/** Service summaries with their Amens; `amen` is null until database/member_amens.sql has been run. */
function mapi_summaries(mysqli $conn, int $memberId, int $limit): array
{
    $items = mc_service_summaries($conn, $memberId, $limit);
    $amens = mc_amens($conn, $memberId, 'summary', array_map(fn($s) => (string)$s['id'], $items));
    foreach ($items as &$item) $item['amen'] = $amens[(string)$item['id']] ?? null;
    unset($item);
    return $items;
}

/** Devotionals, weekly readings, Bible studies and discipleship lessons (?type=). */
function mapi_action_grow(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    $type = (string)($_GET['type'] ?? 'devotional');
    if (!isset(FAITH_TYPES[$type])) mapi_fail(422, 'Unknown kind of lesson.');
    mapi_ok(['items' => fw_faith_items($conn, $auth['member_id'], $type), 'empty' => FAITH_TYPES[$type]['empty']]);
}

/** Testimonies or the church's prayer list (?kind=testimony or request), and what this member sent. */
function mapi_action_fellowship(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    $isTestimony = ($_GET['kind'] ?? 'testimony') === 'testimony';
    mapi_ok(['items' => $isTestimony ? fw_testimonies($conn, $auth['member_id']) : fw_prayer_list($conn, $auth['member_id']),
        'mine' => fw_mine($conn, $auth['member_id'], $isTestimony ? 'testimony' : 'request'),
        // The app offers recording only when this is true.
        'voice' => fw_voice_ready($conn), 'voice_max_seconds' => VOICE_MAX_SECONDS]);
}

/** The recording of a testimony or prayer request (?kind=&id=): the sound itself, not JSON. */
function mapi_action_fellowship_voice(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    $path = fw_voice_path($conn, $auth['member_id'], ($_GET['kind'] ?? '') === 'testimony' ? 'testimony' : 'request', (int)($_GET['id'] ?? 0));
    if ($path === null) mapi_fail(404, 'That voice note is no longer available.');
    voice_send($path);
}

/** One part of My Family & Church (?section=): the member's children in the registers, zones, departments or their union. */
function mapi_action_family_church(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    mapi_require_member($auth);
    $section = (string)($_GET['section'] ?? '');
    if (!isset((FAMILY_SECTIONS + fc_church_sections($conn, $auth['member_id']))[$section])) mapi_fail(404, 'That page is not available for your account.');
    mapi_ok(['items' => fc_rows($conn, $section, $auth['member_id'])]);
}

/** JSON, or a form with the recording in the file field "voice" and its length in voice_seconds. */
function mapi_action_send_fellowship(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    mapi_require_member($auth);
    $in = mapi_input();
    $isTestimony = ($in['kind'] ?? '') === 'testimony';
    try {
        fw_send($conn, $auth['member_id'], $isTestimony ? 'testimony' : 'request', (string)($in['title'] ?? ''), (string)($in['body'] ?? ''), !empty($in['show_name']), !empty($in['share']),
            isset($_FILES['voice']) ? (array)$_FILES['voice'] : null, (int)($in['voice_seconds'] ?? 0));
    } catch (mysqli_sql_exception $e) {
        throw $e;
    } catch (RuntimeException $e) {
        mapi_fail(422, $e->getMessage());
    }
    mapi_ok(['message' => $isTestimony ? 'Thank you. A church leader will read it before it is shared.' : 'Your request has reached the church leaders. We are praying with you.']);
}

/** The member withdraws what they sent, or says that a prayer was answered. */
function mapi_action_set_fellowship(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    mapi_require_member($auth);
    $in = mapi_input();
    if (!fw_set_mine($conn, $auth['member_id'], ($in['kind'] ?? '') === 'testimony' ? 'testimony' : 'request', (int)($in['id'] ?? 0), (string)($in['status'] ?? ''))) mapi_fail(404, 'That is no longer available.');
    mapi_ok(['message' => 'Saved.']);
}

/** The Prayer Guide, with the prayer for this time of day. */
function mapi_action_prayers(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    $prayers = mc_prayers($conn);
    $now = mc_prayer_now($conn, $prayers);
    $amens = mc_amens($conn, $auth['member_id'], 'prayer', array_column($prayers, 'key'));
    foreach ($prayers as &$prayer) $prayer['amen'] = $amens[$prayer['key']] ?? null;
    unset($prayer);
    mapi_ok(['now' => $now['key'], 'items' => $prayers]);
}

/** Whether it is time to pray (`reminder` is null when the member has no popup). POST answer: done or snooze. */
function mapi_action_prayer_reminder(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        mapi_require_member($auth);
        $answer = mapi_input()['answer'] ?? '';
        if (!in_array($answer, ['done', 'snooze'], true)) mapi_fail(422, 'Unknown answer.');
        if (pr_ready($conn)) pr_answer($conn, $auth['member_id'], $answer);
    }
    mapi_ok(['reminder' => pr_status($conn, $auth['member_id'])]);
}

/** Says Amen to the Word for today, a prayer or a service summary, or takes it back. */
function mapi_action_amen(mysqli $conn): never
{
    mapi_require_method('POST');
    $auth = mapi_auth($conn);
    mapi_require_member($auth);
    $in = mapi_input();
    $amen = mc_toggle_amen($conn, $auth['member_id'], (string)($in['type'] ?? ''), (string)($in['key'] ?? ''));
    if ($amen === null) mapi_fail(404, 'That is no longer available.');
    mapi_ok(['amen' => $amen]);
}

/* ------------------------------------------------------------------ notes */

/** The signed-in member, for their private notes. */
function mapi_notes_member(mysqli $conn, string $method = 'POST'): int
{
    mapi_require_method($method);
    $auth = mapi_auth($conn);
    mapi_require_member($auth);
    nb_install($conn);
    return $auth['member_id'];
}

/** `can_pin` is false until database/notes_and_word_reading.sql has been run. */
function mapi_action_notes(mysqli $conn): never
{
    $memberId = mapi_notes_member($conn, 'GET');
    mapi_ok(['items' => nb_notes($conn, $memberId), 'can_pin' => nb_has_colors($conn), 'today' => church_now()->format('Y-m-d')]);
}

/** Adds a note, or changes one when `id` is sent. */
function mapi_action_save_note(mysqli $conn): never
{
    $memberId = mapi_notes_member($conn);
    $in = mapi_input();
    $text = static fn(string $key): string => is_scalar($in[$key] ?? '') ? (string)($in[$key] ?? '') : '';
    try {
        $id = nb_save($conn, $memberId, (int)$text('id'), $text('title'), $text('text'), $text('date') ?: church_now()->format('Y-m-d'), $text('color'));
    } catch (InvalidArgumentException $e) {
        mapi_fail(422, $e->getMessage());
    }
    mapi_ok(['id' => $id, 'message' => 'Note saved.']);
}

function mapi_action_pin_note(mysqli $conn): never
{
    $memberId = mapi_notes_member($conn);
    if (!nb_toggle_pin($conn, $memberId, (int)(mapi_input()['id'] ?? 0))) mapi_fail(404, 'Note was not found.');
    mapi_ok();
}

function mapi_action_delete_note(mysqli $conn): never
{
    $memberId = mapi_notes_member($conn);
    if (!nb_delete($conn, $memberId, (int)(mapi_input()['id'] ?? 0))) mapi_fail(404, 'Note was not found.');
    mapi_ok(['message' => 'Note deleted.']);
}

/* ------------------------------------------------------------------ giving */

function mapi_action_giving(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    mapi_require_member($auth, 'Giving history is for member accounts.');
    $type = (string)($_GET['type'] ?? 'contributions');
    // Members follow their pledges, projects and events only; older app versions still ask for these.
    if (in_array($type, ['tithe', 'thanksgiving', 'offertory', 'good_samaritan'], true)) mapi_fail(403, 'This giving is between you and God, so it is not shown here. See your pledges and contributions instead.');

    // The same records as My Pledges & Support on the website: projects and campaigns, or events.
    if ($type === 'contributions') {
        $items = array_map(fn($r) => ['date' => $r['date'], 'amount' => (float)$r['amount'], 'reference' => $r['receipt_no'],
            'description' => $r['project'], 'payment_method' => $r['payment_method']], mc_project_contributions($conn, $auth['member_id']));
    } elseif ($type === 'events') {
        $items = array_map(fn($r) => ['date' => $r['date'], 'amount' => (float)$r['amount_paid'], 'reference' => null,
            'description' => $r['event'], 'payment_method' => null, 'kind' => $r['type'],
            'amount_pledged' => $r['amount_pledged'] === '' ? null : (float)$r['amount_pledged']], mc_event_contributions($conn, $auth['member_id']));
    } else {
        mapi_fail(422, 'Unknown giving type.');
    }
    mapi_ok(['type' => $type, 'total' => array_sum(array_column($items, 'amount')), 'items' => $items]);
}

function mapi_action_pledges(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    mapi_require_member($auth, 'My pledges is for member accounts.');
    if (!mapi_table($conn, 'pledges')) mapi_ok(['items' => []]);
    $projectJoin = mapi_table($conn, 'projects') ? 'LEFT JOIN projects pr ON pr.id=p.project_id' : '';
    $projectName = $projectJoin ? 'pr.name' : 'NULL';
    [$typeSelect, $typeJoin] = pledge_purpose_sql($conn);
    $items = mapi_rows($conn, "SELECT p.id, p.pledge_no, p.pledge_reason, $projectName AS project_name $typeSelect,
            p.amount_pledged, p.amount_paid, p.pledge_date, p.due_date, p.status
        FROM pledges p $projectJoin $typeJoin WHERE p.member_id=? ORDER BY p.pledge_date DESC, p.id DESC", 'i', [$auth['member_id']]);

    $payments = [];
    if ($items && mapi_table($conn, 'pledge_payments')) {
        $ids = array_map(fn($p) => (int)$p['id'], $items);
        $rows = mapi_rows($conn, 'SELECT pledge_id, amount, paid_on, method, receipt_no FROM pledge_payments WHERE pledge_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY paid_on DESC, id DESC', str_repeat('i', count($ids)), $ids);
        foreach ($rows as $r) $payments[(int)$r['pledge_id']][] = ['amount' => (float)$r['amount'], 'paid_on' => $r['paid_on'], 'method' => $r['method'], 'receipt_no' => $r['receipt_no']];
    }
    foreach ($items as &$p) {
        $p['purpose'] = pledge_purpose($p);
        $p['id'] = (int)$p['id'];
        $p['amount_pledged'] = (float)$p['amount_pledged'];
        $p['amount_paid'] = (float)$p['amount_paid'];
        $p['balance'] = max(0, $p['amount_pledged'] - $p['amount_paid']);
        $p['payments'] = $payments[$p['id']] ?? [];
    }
    unset($p);
    mapi_ok(['items' => $items]);
}

/* ------------------------------------------------------------------ church news */

function mapi_published_announcements(mysqli $conn, int $memberId): array
{
    if (!mapi_table($conn, 'church_announcements')) return [];
    return mapi_rows($conn, "SELECT id, title, message, priority, COALESCE(publish_from, created_at) AS published_at
        FROM church_announcements
        WHERE status='Published' AND (publish_from IS NULL OR publish_from<=NOW()) AND (publish_until IS NULL OR publish_until>=NOW())" . mc_audience_sql($conn, 'church_announcement_departments', 'announcement_id', 'church_announcements.id', $memberId) . "
        ORDER BY FIELD(priority,'Urgent','Important','Normal'), publish_from DESC, id DESC LIMIT 100");
}

function mapi_upcoming_programs(mysqli $conn, int $memberId): array
{
    if (!mapi_table($conn, 'church_programs')) return [];
    return mapi_rows($conn, "SELECT id, title, description, program_date, start_time, end_time, venue, program_type, meeting_link, status
        FROM church_programs
        WHERE program_date>=CURDATE() AND COALESCE(status,'Scheduled') NOT IN ('Cancelled','Draft')" . mc_audience_sql($conn, 'church_program_departments', 'program_id', 'church_programs.id', $memberId) . "
        ORDER BY program_date, start_time, id LIMIT 100");
}

function mapi_action_announcements(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    mapi_ok(['items' => mapi_published_announcements($conn, $auth['member_id'])]);
}

function mapi_action_programs(mysqli $conn): never
{
    $auth = mapi_auth($conn);
    mapi_ok(['items' => mapi_upcoming_programs($conn, $auth['member_id'])]);
}

/* ------------------------------------------------------------------ worship */

function mapi_action_order_of_service(mysqli $conn): never
{
    mapi_auth($conn);
    if (!mapi_table($conn, 'service_orders')) mapi_ok(['orders' => [], 'order' => null]);
    $orders = mapi_rows($conn, "SELECT id, title, service_type, service_date, service_time, notes FROM service_orders
        WHERE status='Published' ORDER BY service_date DESC, service_time DESC, id DESC");
    $selectedId = (int)($_GET['id'] ?? 0);
    $order = null;
    foreach ($orders as $o) if ((int)$o['id'] === $selectedId) $order = $o;
    if (!$order && $orders) {
        // Default to the next service (today or later); otherwise the most recent one.
        $upcoming = array_filter($orders, fn($o) => $o['service_date'] >= date('Y-m-d'));
        $order = $upcoming ? end($upcoming) : $orders[0];
    }
    if ($order) {
        $order['id'] = (int)$order['id'];
        $order['items'] = mapi_rows($conn, "SELECT i.item_title, i.led_by, i.details, h.id AS hymn_id, h.hymn_number, h.title AS hymn_title
            FROM service_order_items i LEFT JOIN church_hymns h ON h.id=i.hymn_id AND h.status='Published'
            WHERE i.service_order_id=? ORDER BY i.sort_order, i.id", 'i', [$order['id']]);
    }
    $list = array_map(fn($o) => ['id' => (int)$o['id'], 'title' => $o['title'], 'service_date' => $o['service_date']], $orders);
    mapi_ok(['orders' => $list, 'order' => $order]);
}

function mapi_action_hymns(mysqli $conn): never
{
    mapi_auth($conn);
    if (!mapi_table($conn, 'church_hymns')) mapi_ok(['items' => []]);
    $items = mapi_rows($conn, "SELECT id, hymn_number, title, hymn_book, language, author, theme FROM church_hymns
        WHERE status='Published' ORDER BY hymn_book, CAST(hymn_number AS UNSIGNED), hymn_number, title");
    foreach ($items as &$h) $h['id'] = (int)$h['id'];
    unset($h);
    mapi_ok(['items' => $items]);
}

function mapi_action_hymn(mysqli $conn): never
{
    mapi_auth($conn);
    $id = (int)($_GET['id'] ?? 0);
    $hymn = mapi_table($conn, 'church_hymns')
        ? mapi_row($conn, "SELECT id, hymn_number, title, hymn_book, language, author, tune, theme, scripture_reference, study_notes,
                lyrics, copyright_status, copyright_notice
            FROM church_hymns WHERE id=? AND status='Published' LIMIT 1", 'i', [$id])
        : null;
    if (!$hymn) mapi_fail(404, 'That hymn is not available.');
    mapi_ok(['hymn' => mapi_hymn_public($hymn)]);
}

/** Lyrics are only shown when a right to reproduce them was recorded. */
function mapi_hymn_public(array $hymn): array
{
    $hymn['id'] = (int)$hymn['id'];
    if ($hymn['copyright_status'] === 'Not Entered' || trim((string)$hymn['lyrics']) === '') {
        $hymn['lyrics'] = null;
        $hymn['copyright_notice'] = null;
    }
    return $hymn;
}

/** Every published song with its words, which the app keeps for offline. Sends nothing again while `version` is still current. */
function mapi_action_hymn_texts(mysqli $conn): never
{
    mapi_auth($conn);
    $items = mapi_table($conn, 'church_hymns')
        ? array_map('mapi_hymn_public', mapi_rows($conn, "SELECT id, hymn_number, title, hymn_book, language, author, tune, theme, scripture_reference, study_notes,
                lyrics, copyright_status, copyright_notice
            FROM church_hymns WHERE status='Published' ORDER BY hymn_book, CAST(hymn_number AS UNSIGNED), hymn_number, title, id"))
        : [];
    $version = md5(serialize($items));
    if (($_GET['version'] ?? '') === $version) mapi_ok(['unchanged' => true, 'version' => $version]);
    mapi_ok(['version' => $version, 'items' => $items]);
}

function mapi_action_tips(mysqli $conn): never
{
    mapi_auth($conn);
    $dept = (string)($_GET['dept'] ?? 'health');
    if (!mc_valid_department($dept)) mapi_fail(422, 'Unknown department.');
    $items = mapi_table($conn, 'department_tips')
        ? mapi_rows($conn, "SELECT t.id, t.title, t.content, t.published_at, COALESCE(NULLIF(u.full_name,''), u.username, 'Church Leader') AS author
            FROM department_tips t LEFT JOIN users u ON u.id=t.created_by
            WHERE t.department=? AND t.status='Published' ORDER BY t.published_at DESC, t.id DESC", 's', [$dept])
        : [];
    foreach ($items as &$t) $t['id'] = (int)$t['id'];
    unset($t);
    mapi_ok(['department' => mc_tip_departments()[$dept]['label'], 'items' => $items]);
}
