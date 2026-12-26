<?php
declare(strict_types=1);

/*
 * The church app in Google Play and the Apple App Store. The links are set in Settings, Mobile App,
 * and shown on the sign-in page and the members' home page; a store without a link is not shown.
 */

const APP_STORES = [
    'app_play_url' => ['name' => 'Google Play', 'icon' => 'fa-google-play', 'hosts' => ['play.google.com']],
    'app_apple_url' => ['name' => 'App Store', 'icon' => 'fa-apple', 'hosts' => ['apps.apple.com', 'testflight.apple.com']],
];

/** Whether an address is an https page of that store. */
function app_store_url_valid(string $key, string $url): bool
{
    $parts = parse_url($url);
    return filter_var($url, FILTER_VALIDATE_URL) !== false && ($parts['scheme'] ?? '') === 'https'
        && in_array(strtolower($parts['host'] ?? ''), APP_STORES[$key]['hosts'], true)
        && !isset($parts['user']) && trim($parts['path'] ?? '', '/') !== '';
}

/** The saved links: [setting key => address], only for stores that have one. */
function app_store_links(mysqli $conn): array
{
    $links = [];
    try {
        $result = $conn->query("SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ('app_play_url','app_apple_url')");
        while ($result && $row = $result->fetch_assoc()) $links[$row['setting_key']] = trim((string)$row['setting_value']);
    } catch (Throwable) {
        return []; // No settings table yet.
    }
    $links = array_filter($links, static fn(string $url, string $key): bool => $url !== '' && app_store_url_valid($key, $url), ARRAY_FILTER_USE_BOTH);
    return array_intersect_key(array_replace(APP_STORES, $links), $links);
}

function app_store_buttons(array $links): void
{
    if (!$links) return;
    ?><div class="app-stores"><?php foreach ($links as $key => $url): ?><a href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"><i class="fa-brands <?= APP_STORES[$key]['icon'] ?>" aria-hidden="true"></i><span><small>Get it on</small><?= APP_STORES[$key]['name'] ?></span></a><?php endforeach; ?></div><?php
}
