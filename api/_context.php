<?php
/**
 * Shared helpers for the availability/booking API. Included by api/*.php;
 * does nothing when requested directly.
 */
declare(strict_types=1);

if (!defined('APP_DIR')) {
    http_response_code(404);
    exit;
}

/**
 * Resolve the event + slot engine for a request.
 * - Public:          ?slug=30min
 * - Client resched.: ?slug=..&token=<manage token>   (the booking does not block itself)
 * - Admin resched.:  ?slug=..&booking_id=123         (logged-in admin; ignores notice/window)
 *
 * @return array{0: SlotService, 1: array, 2: ?array} service, event, booking being moved
 */
function api_slot_context(array $q): array
{
    $slug      = is_string($q['slug'] ?? null) ? $q['slug'] : '';
    $token     = is_string($q['token'] ?? null) ? $q['token'] : '';
    $bookingId = isset($q['booking_id']) && is_scalar($q['booking_id']) ? (int) $q['booking_id'] : 0;

    $booking = null;
    $admin   = false;

    if ($bookingId > 0) {
        if (!Auth::check() || Auth::user() === null) {
            json_response(['ok' => false, 'error' => 'Please sign in again.'], 401);
        }
        $booking = BookingService::find($bookingId);
        if ($booking !== null && !Auth::canAccessUser((int) $booking['user_id'])) {
            json_response(['ok' => false, 'error' => 'Booking not found.'], 404);
        }
        $admin   = true;
    } elseif ($token !== '') {
        guard_token_guessing();
        $booking = BookingService::findByToken($token);
        if ($booking === null) {
            note_bad_token();
        }
    }

    if (($bookingId > 0 || $token !== '') && ($booking === null || !in_array($booking['status'], ['pending', 'confirmed'], true))) {
        json_response(['ok' => false, 'error' => 'This booking can no longer be changed.'], 404);
    }
    if ($booking !== null && $booking['event_slug'] !== $slug) {
        json_response(['ok' => false, 'error' => 'Event mismatch.'], 400);
    }

    $event = SlotService::findEvent($slug, !$admin);
    if ($event === null) {
        json_response(['ok' => false, 'error' => 'This event type is not available.'], 404);
    }

    return [new SlotService($event, $booking ? (int) $booking['id'] : null, $admin), $event, $booking];
}

/** Validated client timezone (falls back to host timezone). */
function api_tz(mixed $value): DateTimeZone
{
    $tz = is_string($value) ? $value : '';
    return valid_timezone($tz) ? new DateTimeZone($tz) : host_tz();
}

/** Parse an ISO-8601 UTC start ("2027-01-05T17:00:00Z") into a Unix timestamp, or null. */
function api_parse_start(mixed $value): ?int
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/', $value)) {
        return null;
    }
    try {
        return (new DateTimeImmutable($value))->getTimestamp();
    } catch (Exception) {
        return null;
    }
}

/** Per-IP throttle for read endpoints. */
function api_read_throttle(): void
{
    if ((!Auth::check() || Auth::user() === null) && !rate_limit('availability', 300, 600)) {
        json_response(['ok' => false, 'error' => 'Too many requests. Please wait a few minutes.'], 429);
    }
}
