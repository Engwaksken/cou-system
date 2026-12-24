<?php
declare(strict_types=1);

/** Error page for addresses the web server itself refuses or cannot find (ErrorDocument in .htaccess). */
require_once __DIR__ . '/includes/error-page.php';
app_error_page((int)($_SERVER['REDIRECT_STATUS'] ?? 0) >= 400 ? (int)$_SERVER['REDIRECT_STATUS'] : 404);
