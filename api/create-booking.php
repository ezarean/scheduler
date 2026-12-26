<?php
/**
 * POST api/create-booking.php  (JSON body, X-CSRF-Token header)
 * {slug, start, timezone, name, email, phone?, notes?, website (honeypot), _hp_ts}
 *
 * 200 {"ok":true,"redirect":".../confirmed.php?token=..."}
 * 409 slot taken · 422 validation · 429 rate limited
 */
declare(strict_types=1);
define('IS_API', true);
require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/_context.php';

require_method('POST');
$data = request_json();
Csrf::validatePublic();   // public token works inside third-party iframes

// Anti-spam: honeypot + timing, then per-IP rate limit.
if (!honeypot_passed($data)) {
    log_message('security', 'Honeypot rejected booking from ' . client_ip());
    json_response(['ok' => false, 'error' => 'Please wait a moment and try again.'], 422);
}
if (!rate_limit('booking', max(1, setting_int('booking_rate_limit', 10)), max(60, setting_int('booking_rate_window', 3600)))) {
    json_response(['ok' => false, 'error' => 'Too many booking attempts from your network. Please try again later.'], 429);
}

$event = SlotService::findEvent(is_string($data['slug'] ?? null) ? $data['slug'] : '');
if ($event === null) {
    json_response(['ok' => false, 'error' => 'This event type is not available.'], 404);
}

$start = api_parse_start($data['start'] ?? null);
if ($start === null) {
    json_response(['ok' => false, 'error' => 'Please choose a time.'], 422);
}
$tz = api_tz($data['timezone'] ?? null)->getName();

// Confirmation emails go to an address the visitor typed: limit them per address too.
$mailTo = valid_email(is_string($data['email'] ?? null) ? $data['email'] : '');
if ($mailTo !== null && !throttle('booking-email', $mailTo, max(20, setting_int('booking_rate_limit', 10)), 86400)) {
    json_response(['ok' => false, 'error' => 'There are already many bookings for this email address today. Please try again tomorrow or contact us directly.'], 429);
}

$text = static fn (string $k): string => is_scalar($data[$k] ?? null) ? (string) $data[$k] : '';

try {
    $result = BookingService::create($event, $start, [
        'name'  => $text('name'),
        'email' => $text('email'),
        'phone' => $text('phone'),
        'notes' => $text('notes'),
    ], $tz, true, is_array($data['answers'] ?? null) ? $data['answers'] : []);
} catch (SlotTakenException $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 409);
} catch (InvalidArgumentException $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 422);
}

json_response(['ok' => true, 'redirect' => url('confirmed.php', ['token' => $result['token']])]);
