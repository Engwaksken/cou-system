<?php
declare(strict_types=1);

/**
 * The site's error page, for missing pages, refused access and failures. It uses no database, session or other
 * include, so it still works when one of those is what failed. Technical details go to the error log only.
 */
function app_error_page(int $code, ?string $message = null): never
{
    $known = [
        400 => ['That request did not work', 'Something in the request was not right. Go back and try again.'],
        403 => ['You cannot open this page', 'Your account does not have access to it. If you think it should, ask the church office.'],
        404 => ['We could not find that page', 'It may have moved, or the link may be wrong.'],
        500 => ['Something went wrong on our side', 'Your information is safe. Please try again in a few minutes.'],
        503 => ['We will be back shortly', 'The church system cannot be reached right now. Please try again in a few minutes.'],
    ];
    if (!isset($known[$code])) $code = $code >= 500 ? 500 : 404;
    [$title, $text] = $known[$code];
    $text = $message ?? $text;

    while (ob_get_level() > 0 && @ob_end_clean());
    $path = strtolower((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
    $wantsJson = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || str_contains($path, '/api/')
        || str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json');
    if (!headers_sent()) {
        http_response_code($code);
        header('Cache-Control: no-store');
        header('Content-Type: ' . ($wantsJson ? 'application/json' : 'text/html') . '; charset=utf-8');
    }
    if ($wantsJson) exit(json_encode(['success' => false, 'message' => $message ?? $title . '. ' . $text]));

    $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $home = $e(defined('BASE_URL') ? BASE_URL : '/');
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $e($title) ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#ebe6f6;color:#1e1e2d;font:17px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}
body::before{content:'';position:fixed;inset:0;z-index:-1;pointer-events:none;background:url('<?= $home ?>assets/img/bg-rays.svg') top right/min(640px,90vw) no-repeat,url('<?= $home ?>assets/img/bg-hills.svg') bottom center/max(100%,1100px) auto no-repeat,url('<?= $home ?>assets/img/bg-crosses.svg')}
main{width:100%;max-width:540px;overflow:hidden;border-radius:22px;background:#fff;text-align:center;box-shadow:0 10px 40px rgba(74,30,143,.16)}
.top{padding:34px 24px 26px;background:linear-gradient(135deg,#330f6e,#6b35c7);color:#fff}
.top svg{width:54px;height:54px;color:#f0c040}
.top p{margin:10px auto 0;max-width:400px;font-family:Georgia,"Times New Roman",serif;font-size:19px;line-height:1.5}
.top small{color:#f0c040;font-size:15px;font-weight:700}
.body{padding:28px 28px 32px}
h1{margin:0 0 6px;font-size:25px;line-height:1.3}
.body p{margin:0 0 22px;color:#5b6170}
.actions{display:flex;flex-wrap:wrap;justify-content:center;gap:10px}
.actions a,.actions button{min-height:46px;padding:10px 22px;border:1px solid #4a1e8f;border-radius:999px;background:#fff;color:#4a1e8f;font:inherit;font-weight:700;text-decoration:none;cursor:pointer}
.actions a.main{background:#4a1e8f;color:#fff}
.code{margin:20px 0 0!important;font-size:14px}
</style>
</head>
<body><main>
<div class="top"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M10.5 2h3v5.5H19v3h-5.5V22h-3V10.5H5v-3h5.5z"/></svg>
<p>Thy word is a lamp unto my feet, and a light unto my path.</p><small>Psalm 119:105</small></div>
<div class="body"><h1><?= $e($title) ?></h1><p><?= $e($text) ?></p>
<div class="actions"><a class="main" href="<?= $home ?>dashboard">Go to Home</a><button type="button" onclick="<?= $code >= 500 ? 'location.reload()' : 'history.back()' ?>"><?= $code >= 500 ? 'Try again' : 'Go back' ?></button></div>
<p class="code">Error <?= $code ?></p></div>
</main></body>
</html>
    <?php
    exit;
}

/** Shows the error page for failures nothing else caught, and logs them. Command-line scripts keep PHP's own output. */
function app_handle_errors(): void
{
    if (PHP_SAPI === 'cli') return;
    set_exception_handler(static function (Throwable $e): void {
        error_log('Uncaught ' . $e);
        app_error_page(500);
    });
    register_shutdown_function(static function (): void {
        $error = error_get_last();
        // PHP has already logged it.
        if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) app_error_page(500);
    });
}
