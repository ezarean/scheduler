<?php
/**
 * GET api/slots.php?slug=30min&date=2027-01-05&tz=Europe/Berlin
 * → {"ok":true,"date":"2027-01-05","slots":["2027-01-05T17:00:00Z", ...]}
 * Slot starts are UTC; the browser formats them in the chosen timezone.
 */
declare(strict_types=1);
define('IS_API', true);
require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/_context.php';

require_method('GET');
header('Cache-Control: no-store');
api_read_throttle();

[$svc] = api_slot_context($_GET);
$tz    = api_tz($_GET['tz'] ?? null);
$date  = is_string($_GET['date'] ?? null) ? $_GET['date'] : '';

$d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
if ($d === false || $d->format('Y-m-d') !== $date) {
    json_response(['ok' => false, 'error' => 'Invalid date.'], 400);
}

json_response([
    'ok'    => true,
    'date'  => $date,
    'slots' => array_map(static fn (int $ts) => gmdate('Y-m-d\TH:i:s\Z', $ts), $svc->slotsForDate($date, $tz)),
]);
