<?php
declare(strict_types=1);

/** Thrown when a slot was taken (or became invalid) between viewing and booking. */
final class SlotTakenException extends RuntimeException
{
}

/**
 * Creates, confirms, cancels and reschedules bookings.
 *
 * Double-booking protection (3 layers):
 *  1. The requested start must be one SlotService would offer right now.
 *  2. Inside a transaction, the host's users row is locked (SELECT ... FOR UPDATE),
 *     so concurrent booking attempts for that host run one at a time; then a
 *     locking overlap query re-checks live bookings (buffers included).
 *  3. The UNIQUE (user_id, active_slot) key rejects two live bookings with the
 *     same start even if a bug ever skipped layers 1–2.
 *
 * Emails are sent after COMMIT, never while holding locks.
 */
final class BookingService
{
    /**
     * Book a slot.
     *
     * @param array $client name, email, phone, notes
     * @return array{booking: array, token: string}  token = client's manage-link secret (shown once)
     * @throws SlotTakenException|InvalidArgumentException
     */
    public static function create(array $event, int $startTs, array $client, string $clientTz, bool $notify = true, array $answers = []): array
    {
        $client['answers'] = self::validateAnswers($event, $answers);
        self::assertFreeNow($event, $startTs);
        $result = self::insertLocked($event, $startTs, $client, $clientTz, null, false);
        $result['booking'] = CalendarPush::booking($result['booking']);   // before the email: it may add a Meet link

        if ($notify) {
            Notifier::bookingCreated($result['booking'], $result['token']);
        }
        return $result;
    }

    /**
     * Move a live booking to a new start. The old row becomes 'rescheduled';
     * a new row keeps the same calendar UID (so invites update in place).
     *
     * @param string $by 'client' | 'admin' (admins may ignore notice/window)
     * @return array{booking: array, token: string, old: array}
     */
    public static function reschedule(int $bookingId, int $newStartTs, string $by = 'client', bool $notify = true): array
    {
        $old = self::find($bookingId);
        if ($old === null || !in_array($old['status'], ['pending', 'confirmed'], true)) {
            throw new InvalidArgumentException('This booking can no longer be changed.');
        }
        if ($by === 'client' && strtotime($old['start_utc'] . ' UTC') <= time()) {
            throw new InvalidArgumentException('This meeting has already started.');
        }

        $event = $old['event_type_id'] ? Database::fetch('SELECT * FROM event_types WHERE id = ?', [(int) $old['event_type_id']]) : null;
        if ($event === null) {
            throw new InvalidArgumentException('The event type for this booking no longer exists.');
        }

        $client = [
            'name'  => $old['client_name'],
            'email' => $old['client_email'],
            'phone' => $old['client_phone'],
            'notes' => $old['client_notes'],
            'answers' => $old['answers'],   // already validated JSON
        ];

        if ($by === 'client') {
            self::assertFreeNow($event, $newStartTs);
        }
        $result = self::insertLocked($event, $newStartTs, $client, (string) $old['client_timezone'], $old, $by === 'admin');
        $result['booking'] = CalendarPush::booking($result['booking']);
        $result['old'] = self::find($bookingId) ?? $old;

        if ($notify) {
            Notifier::bookingRescheduled($result['booking'], $result['old'], $result['token'], $by);
        }
        return $result;
    }

    /** Ask connected Google / Microsoft / iCloud calendars directly; the cached copy may be minutes old. */
    private static function assertFreeNow(array $event, int $start): void
    {
        $from = $start - (int) $event['buffer_before_minutes'] * 60;
        $to   = $start + ((int) $event['duration_minutes'] + (int) $event['buffer_after_minutes']) * 60;
        if ((new SlotService($event))->isSlotAvailable($start) && CalendarSync::isBusyNow((int) $event['user_id'], $from, $to)) {
            throw new SlotTakenException('That time is no longer available. Please pick another slot.');
        }
    }

    /** Approve a pending booking. */
    public static function confirm(int $bookingId, bool $notify = true): array
    {
        $changed = Database::execute(
            "UPDATE bookings SET status = 'confirmed', ics_sequence = ics_sequence + 1
              WHERE id = ? AND status = 'pending'",
            [$bookingId]
        );
        $booking = self::find($bookingId);
        if (!$changed || $booking === null) {
            throw new InvalidArgumentException('Only pending bookings can be confirmed.');
        }
        $booking = CalendarPush::booking($booking);
        if ($notify) {
            Notifier::bookingConfirmed($booking);
        }
        return $booking;
    }

    /** Cancel a live booking ($by: 'client' | 'admin'). */
    public static function cancel(int $bookingId, string $by, string $reason = '', bool $notify = true): array
    {
        $by     = $by === 'admin' ? 'admin' : 'client';
        $reason = mb_substr(trim($reason), 0, 500);

        $changed = Database::execute(
            "UPDATE bookings
                SET status = 'cancelled', cancelled_by = ?, cancel_reason = ?, ics_sequence = ics_sequence + 1
              WHERE id = ? AND status IN ('pending', 'confirmed')",
            [$by, $reason !== '' ? $reason : null, $bookingId]
        );
        $booking = self::find($bookingId);
        if (!$changed || $booking === null) {
            throw new InvalidArgumentException('This booking is already cancelled or was rescheduled.');
        }
        $booking = CalendarPush::booking($booking);
        if ($notify) {
            Notifier::bookingCancelled($booking, $by, $reason);
        }
        return $booking;
    }

    /** Columns joined onto every booking: event details + host profile. */
    public const SELECT = "SELECT b.*, COALESCE(NULLIF(b.meet_url, ''), NULLIF(et.location, ''), ELT(et.auto_meet, 'Google Meet', 'Microsoft Teams')) AS location,
                                  et.auto_meet, et.color, et.slug AS event_slug, et.is_active AS event_active,
                                  u.name AS host_name, u.email AS host_email, u.timezone AS host_timezone,
                                  u.username AS host_username, u.avatar_path AS host_avatar
                             FROM bookings b
                             LEFT JOIN event_types et ON et.id = b.event_type_id
                             LEFT JOIN users u ON u.id = b.user_id";

    /** Booking with event + host details, or null. */
    public static function find(int $id): ?array
    {
        return Database::fetch(self::SELECT . ' WHERE b.id = ?', [$id]);
    }

    /** Plaintext manage token (null for v1 bookings created before v2). */
    public static function manageToken(array $booking): ?string
    {
        $t = decrypt_secret($booking['manage_token_enc'] ?? null);
        return preg_match('/^[a-f0-9]{64}$/', $t) && hash_equals((string) $booking['manage_token_hash'], token_hash($t)) ? $t : null;
    }

    /**
     * Intake questions of an event type:
     * [['id' => 'q1', 'label' => .., 'type' => text|textarea|select, 'required' => bool, 'options' => []], ...]
     */
    public static function questions(array $event): array
    {
        $raw = $event['questions'] ?? null;
        $q   = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        return is_array($q) ? array_values(array_filter($q, static fn ($x) => is_array($x) && isset($x['id'], $x['label'], $x['type']))) : [];
    }

    /**
     * Check submitted answers against the event's questions.
     * Returns JSON for storage (or null when the event has no questions).
     */
    public static function validateAnswers(array $event, array $answers): ?string
    {
        $out = [];
        foreach (self::questions($event) as $q) {
            $val = $answers[$q['id']] ?? '';
            $val = is_scalar($val) ? trim(str_replace("\r\n", "\n", (string) $val)) : '';
            $val = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $val) ?? '';
            if ($q['type'] !== 'textarea') {
                $val = str_replace("\n", ' ', $val);
            }
            if (mb_strlen($val) > ($q['type'] === 'textarea' ? 2000 : 300)) {
                throw new InvalidArgumentException('"' . $q['label'] . '" is too long.');
            }
            if ($q['type'] === 'select' && $val !== '' && !in_array($val, (array) ($q['options'] ?? []), true)) {
                throw new InvalidArgumentException('Please choose a valid option for "' . $q['label'] . '".');
            }
            if (!empty($q['required']) && $val === '') {
                throw new InvalidArgumentException('Please answer "' . $q['label'] . '".');
            }
            $out[] = ['id' => $q['id'], 'label' => $q['label'], 'answer' => $val];
        }
        return $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : null;
    }

    /** Booking by the client's manage token (plaintext from the URL), or null. */
    public static function findByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $id = Database::value('SELECT id FROM bookings WHERE manage_token_hash = ?', [token_hash($token)]);
        return $id === null ? null : self::find((int) $id);
    }

    // =================================================================

    /**
     * The locked transaction shared by create() and reschedule().
     * $old: the booking being moved (or null for a new booking).
     */
    private static function insertLocked(array $event, int $startTs, array $client, string $clientTz, ?array $old, bool $adminOverride): array
    {
        $client = self::validateClient($client);
        if (!valid_timezone($clientTz)) {
            $clientTz = host_tz()->getName();
        }

        $duration = (int) $event['duration_minutes'] * 60;
        $start    = $startTs;
        $end      = $start + $duration;
        $bStart   = $start - (int) $event['buffer_before_minutes'] * 60;
        $bEnd     = $end + (int) $event['buffer_after_minutes'] * 60;

        $token = bin2hex(random_bytes(32));
        $uid   = bin2hex(random_bytes(16));

        $slots = new SlotService($event, $old ? (int) $old['id'] : null, $adminOverride);

        // Layer 1 (fast fail before taking any lock).
        if (!$slots->isSlotAvailable($start)) {
            throw new SlotTakenException('That time is no longer available. Please pick another slot.');
        }

        try {
            $bookingId = Database::transaction(function (PDO $db) use ($event, $old, $slots, $start, $end, $bStart, $bEnd, $client, $clientTz, $token, $uid, $duration): int {
                // Layer 2a: serialize all booking writes for this host.
                $lock = $db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
                $lock->execute([(int) $event['user_id']]);
                if ($lock->fetchColumn() === false) {
                    throw new RuntimeException('Host account not found.');
                }

                // Layer 2b: locking read always sees the latest committed rows.
                $overlap = $db->prepare(
                    "SELECT id FROM bookings
                      WHERE user_id = ? AND status IN ('pending', 'confirmed')
                        AND block_start_utc < ? AND block_end_utc > ?
                        AND id <> ?
                      LIMIT 1 FOR UPDATE"
                );
                $overlap->execute([(int) $event['user_id'], gmdate('Y-m-d H:i:s', $bEnd), gmdate('Y-m-d H:i:s', $bStart), $old ? (int) $old['id'] : 0]);
                if ($overlap->fetchColumn() !== false || !$slots->isSlotAvailable($start)) {
                    throw new SlotTakenException('Someone just booked that time. Please pick another slot.');
                }

                $status = (int) $event['requires_confirmation'] === 1 ? 'pending' : 'confirmed';
                if ($old && $old['status'] === 'confirmed') {
                    $status = 'confirmed'; // an approved meeting stays approved when moved
                }

                // Free the old slot first so the unique key never trips on a same-start move.
                if ($old) {
                    $upd = $db->prepare(
                        "UPDATE bookings SET status = 'rescheduled', ics_sequence = ics_sequence + 1
                          WHERE id = ? AND status IN ('pending', 'confirmed')"
                    );
                    $upd->execute([(int) $old['id']]);
                    if ($upd->rowCount() !== 1) {
                        throw new InvalidArgumentException('This booking was changed in the meantime. Please reload.');
                    }
                }

                return Database::insert('bookings', [
                    'uid'                 => $uid,
                    'ics_uid'             => $old ? $old['ics_uid'] : $uid,
                    'manage_token_hash'   => token_hash($token),
                    'user_id'             => (int) $event['user_id'],
                    'event_type_id'       => (int) $event['id'],
                    'event_title'         => $event['title'],
                    'duration_minutes'    => (int) ($duration / 60),
                    'start_utc'           => gmdate('Y-m-d H:i:s', $start),
                    'end_utc'             => gmdate('Y-m-d H:i:s', $end),
                    'block_start_utc'     => gmdate('Y-m-d H:i:s', $bStart),
                    'block_end_utc'       => gmdate('Y-m-d H:i:s', $bEnd),
                    'client_name'         => $client['name'],
                    'client_email'        => $client['email'],
                    'client_phone'        => $client['phone'],
                    'client_notes'        => $client['notes'],
                    'client_timezone'     => $clientTz,
                    'answers'             => $client['answers'],
                    'meet_url'            => $old['meet_url'] ?? null,   // same video room after a move
                    'manage_token_enc'    => encrypt_secret($token),
                    'status'              => $status,
                    'rescheduled_from_id' => $old ? (int) $old['id'] : null,
                    'ics_sequence'        => $old ? (int) $old['ics_sequence'] + 1 : 0,
                    'ip_address'          => PHP_SAPI === 'cli' ? null : ip_binary(),
                ]);
            });
        } catch (PDOException $e) {
            // Layer 3: the unique active_slot key fired.
            if (Database::isDuplicateKey($e)) {
                throw new SlotTakenException('Someone just booked that time. Please pick another slot.');
            }
            throw $e;
        }

        return ['booking' => self::find($bookingId), 'token' => $token];
    }

    /** Normalize and validate client details. */
    public static function validateClient(array $c): array
    {
        $name  = clean_line((string) ($c['name'] ?? ''), 120);
        $email = valid_email((string) ($c['email'] ?? ''));
        $phone = clean_line((string) ($c['phone'] ?? ''), 40);
        $notes = trim(str_replace("\r\n", "\n", (string) ($c['notes'] ?? '')));
        $notes = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $notes) ?? '';

        if (mb_strlen($name) < 2) {
            throw new InvalidArgumentException('Please enter your name.');
        }
        if (without_links($name) !== $name) {   // the name appears in emails and calendar invites
            throw new InvalidArgumentException('Please enter your name without web addresses.');
        }
        if ($email === null) {
            throw new InvalidArgumentException('Please enter a valid email address.');
        }
        if ($phone !== '' && !preg_match('/^[0-9+().\-\s\/x]{5,40}$/i', $phone)) {
            throw new InvalidArgumentException('Please enter a valid phone number.');
        }
        if (mb_strlen($notes) > 2000) {
            throw new InvalidArgumentException('Notes are limited to 2,000 characters.');
        }
        return [
            'name'    => $name,
            'email'   => $email,
            'phone'   => $phone !== '' ? $phone : null,
            'notes'   => $notes !== '' ? $notes : null,
            'answers' => isset($c['answers']) && is_string($c['answers']) ? $c['answers'] : null,
        ];
    }
}
