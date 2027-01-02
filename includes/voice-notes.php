<?php
declare(strict_types=1);

/**
 * Voice notes that members record in the app for a testimony or prayer request. Table columns:
 * database/fellowship_voice_notes.sql. The recordings are private: the folder is closed to browsers, and
 * member/fellowship-voice.php and the app API send one only after fw_voice_path() has allowed it.
 */
const VOICE_MAX_SECONDS = 300;
const VOICE_MAX_BYTES = 8 * 1024 * 1024;

function voice_folder(): string
{
    return __DIR__ . '/../uploads/voice_notes';
}

/** Checks an uploaded recording (one entry of $_FILES). Throws a message for the member. */
function voice_check(array $file): void
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int)($file['size'] ?? 0) > VOICE_MAX_BYTES) throw new RuntimeException('The voice note is too long. Please record a shorter one.');
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) throw new RuntimeException('The voice note did not arrive. Please try again.');
    // The app records AAC in an MP4 file, which has "ftyp" after its first four bytes.
    if (substr((string)file_get_contents($tmp, false, null, 0, 12), 4, 4) !== 'ftyp') throw new RuntimeException('That is not a voice note from the app.');
}

/** Keeps a checked recording and returns its file name. */
function voice_store(array $file): string
{
    $dir = voice_folder();
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('The voice note could not be saved. Please try again.');
    $rules = $dir . '/.htaccess';
    if (!is_file($rules) && file_put_contents($rules, "# Members' voice notes are private.\nRequire all denied\n") === false) throw new RuntimeException('The voice note could not be saved. Please try again.');
    $name = bin2hex(random_bytes(20)) . '.m4a';
    if (!move_uploaded_file((string)$file['tmp_name'], "$dir/$name")) throw new RuntimeException('The voice note could not be saved. Please try again.');
    return $name;
}

/** Full path of a stored recording, or null when the name is not one of ours or the file is gone. */
function voice_file(?string $name): ?string
{
    $path = voice_folder() . '/' . $name;
    return preg_match('/^[a-f0-9]{40}\.m4a$/', (string)$name) && is_file($path) ? $path : null;
}

/** Sends a recording and stops. Answers byte ranges, which Safari needs before it will play anything. */
function voice_send(string $path): never
{
    while (ob_get_level() > 0) ob_end_clean();
    $size = (int)filesize($path);
    [$from, $to] = [0, $size - 1];
    header('Content-Type: audio/mp4');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="voice-note.m4a"');
    header('Cache-Control: private, no-store');
    header('Accept-Ranges: bytes');
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && $m[1] . $m[2] !== '') {
        if ($m[1] === '') $from = max(0, $size - (int)$m[2]);
        else {
            $from = (int)$m[1];
            if ($m[2] !== '') $to = min($to, (int)$m[2]);
        }
        if ($from > $to) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $from-$to/$size");
    }
    header('Content-Length: ' . ($to - $from + 1));
    $in = fopen($path, 'rb');
    fseek($in, $from);
    for ($left = $to - $from + 1; $left > 0 && !feof($in) && !connection_aborted(); $left -= strlen($part)) {
        $part = (string)fread($in, min(65536, $left));
        if ($part === '') break;
        echo $part;
    }
    fclose($in);
    exit;
}
