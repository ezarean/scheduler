<?php
/**
 * GET api/available-days.php?slug=30min&year=2027&month=1&tz=Europe/Berlin
 * → {"ok":true,"days":["2027-01-05",...],"max_date":"2027-03-06"}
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
$year  = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);
$month = filter_var($_GET['month'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);

if ($year === false || $month === false) {
    json_response(['ok' => false, 'error' => 'Invalid month.'], 400);
}

$last = (new DateTimeImmutable('@' . ($svc->lastBookableTs() - 1)))->setTimezone($tz);

json_response([
    'ok'       => true,
    'days'     => $svc->availableDays($year, $month, $tz),
    'max_date' => $last->format('Y-m-d'),
    'timezone' => $tz->getName(),
]);
