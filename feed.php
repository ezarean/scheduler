<?php
/**
 * Private iCal subscription feed: /feed/{token}.ics  or  feed.php?token=...
 *
 * v2: every user has a personal feed (users.feed_token_hash) with their own
 * pending + confirmed bookings. A pre-v2 site-wide feed URL (settings) keeps
 * working and returns all bookings.
 */
declare(strict_types=1);
define('SKIP_SESSION', true);
require __DIR__ . '/app/bootstrap.php';

guard_token_guessing();
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$user  = null;
$legacy = false;

if (preg_match('/^[A-Za-z0-9_-]{20,128}$/', $token)) {
    $user = Database::fetch('SELECT id, name, timezone FROM users WHERE feed_token_hash = ? AND is_active = 1', [token_hash($token)]);
    if ($user === null) {
        $siteHash = (string) setting('ical_feed_token_hash', '');
        $legacy   = $siteHash !== '' && hash_equals($siteHash, token_hash($token));
    }
}

if ($user === null && !$legacy) {
    note_bad_token();
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not found');
}

$rows = Database::fetchAll(
    BookingService::SELECT . "
      WHERE b.status IN ('pending', 'confirmed')
        AND b.start_utc >= (UTC_TIMESTAMP() - INTERVAL 60 DAY)" . ($user ? ' AND b.user_id = ?' : '') . '
      ORDER BY b.start_utc
      LIMIT 3000',
    $user ? [(int) $user['id']] : []
);

$events = [];
foreach ($rows as $b) {
    $events[] = booking_ics_event($b, 'host', ['with_people' => false, 'alarm_minutes' => 10]);
}

$name = (string) setting('site_name', 'Bookings') . ($user ? ' · ' . $user['name'] : '');
$ics  = ics_calendar($events, 'PUBLISH', [
    'X-WR-CALNAME'                    => ics_escape($name),
    'X-WR-CALDESC'                    => ics_escape('Bookings from ' . setting('site_name', 'Scheduler')),
    'X-WR-TIMEZONE'                   => user_tz($user)->getName(),
    'REFRESH-INTERVAL;VALUE=DURATION' => 'PT15M',
    'X-PUBLISHED-TTL'                 => 'PT15M',
]);

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="bookings.ics"');
header('Cache-Control: private, max-age=300');
header('X-Robots-Tag: noindex');
echo $ics;
