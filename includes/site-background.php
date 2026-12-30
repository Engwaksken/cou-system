<?php
/**
 * Background pictures (Site Settings > Appearance > Background Graphics).
 *
 * site_background_css() prints the uploaded website picture over the standard graphics; includes/header.php and the
 * standalone pages print it after their stylesheets. The mobile app gets its own picture from api/member/.
 */

if (!function_exists('site_background_setting')) {
    /** One background setting, or $default when it is missing or empty. */
    function site_background_setting(string $key, string $default = ''): string
    {
        static $settings = null;
        if ($settings === null) {
            $settings = [];
            $conn = $GLOBALS['conn'] ?? null;
            if ($conn instanceof mysqli) {
                try {
                    $res = $conn->query("SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ('web_background','app_background','background_fade')");
                    while ($res && $row = $res->fetch_assoc()) $settings[$row['setting_key']] = trim((string)$row['setting_value']);
                    if ($res) $res->close();
                } catch (Throwable $e) {
                    // No settings table yet: the standard graphics are used.
                }
            }
        }
        $value = $settings[$key] ?? '';
        return $value !== '' ? $value : $default;
    }

    /** How strongly an uploaded background is faded towards the background colour, in percent => label. */
    function site_background_fades(): array
    {
        return [75 => 'Strong (best for photos)', 50 => 'Medium', 25 => 'Light', 0 => 'None (picture as it is)'];
    }

    function site_background_fade(): int
    {
        $fade = (int)site_background_setting('background_fade', '75');
        return isset(site_background_fades()[$fade]) ? $fade : 75;
    }

    /** The background picture uploaded in Settings for 'web' or 'app'; '' when the standard graphics are used. */
    function site_background_url(string $for): string
    {
        $path = site_background_setting($for . '_background');
        if (!preg_match('~^assets/uploads/settings/[A-Za-z0-9_.-]+$~', $path) || !is_file(dirname(__DIR__) . '/' . $path)) return '';
        return (defined('BASE_URL') ? rtrim(BASE_URL, '/') . '/' : '/') . $path;
    }

    /** The uploaded website picture as CSS; '' when the standard graphics are used. */
    function site_background_css(): string
    {
        $picture = site_background_url('web');
        if ($picture === '') return '';
        $veil = 'color-mix(in srgb,var(--bg,#f5f7fb) ' . site_background_fade() . '%,transparent)';
        return '<style>body::before{background:linear-gradient(' . $veil . ',' . $veil . '),url("' . $picture . '") center/cover no-repeat}</style>';
    }
}
