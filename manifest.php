<?php
/**
 * Web app manifest, built from Settings → Branding.
 *
 *   manifest.php              the admin app (opens admin/index.php)
 *   manifest.php?app=booking  what visitors get if they install a public page,
 *                             so a client's home-screen icon never opens your admin login
 */
declare(strict_types=1);
define('SKIP_SESSION', true);
require __DIR__ . '/app/bootstrap.php';

$isBooking = ($_GET['app'] ?? '') === 'booking';
$name      = (string) setting('site_name', 'Book a Meeting');
$short     = app_short_name();

/** Icon URL relative to this file, versioned so replaced icons show up. */
$icon = static function (string $file): string {
    $path = ROOT_DIR . '/assets/icons/' . $file;
    return './assets/icons/' . $file . '?v=' . (is_file($path) ? filemtime($path) : APP_VERSION);
};
$shortcutIcon = [['src' => $icon('icon-192x192.png'), 'sizes' => '192x192', 'type' => 'image/png']];
$shortcut = static fn (string $label, string $short, string $url): array
    => ['name' => $label, 'short_name' => $short, 'url' => $url, 'icons' => $shortcutIcon];

$manifest = [
    'id'               => $isBooking ? './index.php' : './admin/index.php',
    'name'             => $name,
    'short_name'       => $short,
    'description'      => $isBooking ? 'Pick a time and book a meeting.' : 'Bookings, calendar and availability for ' . $name . '.',
    'start_url'        => $isBooking ? './index.php' : './admin/index.php',
    'scope'            => './',
    'display'          => 'standalone',
    'orientation'      => 'portrait',
    'lang'             => 'en',
    'dir'              => 'ltr',
    'theme_color'      => brand_hex(),
    'background_color' => '#F8FAFC',
    'categories'       => ['business', 'productivity'],
    'icons'            => [
        ['src' => $icon('icon-192x192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => $icon('icon-512x512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => $icon('maskable-512x512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
];
if (!$isBooking) {
    $manifest['shortcuts'] = [
        $shortcut('Agenda', 'Agenda', './admin/calendar.php?view=agenda'),
        $shortcut('Bookings', 'Bookings', './admin/bookings.php'),
        $shortcut('Notifications', 'Alerts', './admin/notifications.php'),
        $shortcut('My booking page', 'Booking page', './index.php'),
    ];
}

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache');
echo json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
