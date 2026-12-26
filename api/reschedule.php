<?php
/**
 * POST api/reschedule.php  (JSON body, X-CSRF-Token header)
 * Client: {slug, start, token}       Admin: {slug, start, booking_id}
 */
declare(strict_types=1);
define('IS_API', true);
require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/_context.php';

require_method('POST');
$data = request_json();
// Admins (booking_id) need their session token; clients may use the public token.
empty($data['booking_id']) ? Csrf::validatePublic() : Csrf::validate();

[, , $booking] = api_slot_context($data);
if ($booking === null) {
    json_response(['ok' => false, 'error' => 'Booking not found.'], 404);
}
$isAdmin = !empty($data['booking_id']);

if (!$isAdmin && !rate_limit('reschedule', 10, 3600)) {
    json_response(['ok' => false, 'error' => 'Too many attempts. Please try again later.'], 429);
}

$start = api_parse_start($data['start'] ?? null);
if ($start === null) {
    json_response(['ok' => false, 'error' => 'Please choose a time.'], 422);
}

try {
    $result = BookingService::reschedule((int) $booking['id'], $start, $isAdmin ? 'admin' : 'client');
} catch (SlotTakenException $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 409);
} catch (InvalidArgumentException $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 422);
}

if ($isAdmin) {
    flash('success', 'Booking moved to ' . fmt_range($result['booking']['start_utc'], $result['booking']['end_utc']) . '. The client was notified.');
    json_response(['ok' => true, 'redirect' => url('admin/bookings.php', ['view' => (int) $result['booking']['id']])]);
}
json_response(['ok' => true, 'redirect' => url('confirmed.php', ['token' => $result['token'], 'rescheduled' => 1])]);
