<?php
declare(strict_types=1);

/**
 * Writes bookings into connected Google / Microsoft / iCloud calendars.
 *
 * Works from the booking's current state, not from single events: a confirmed
 * booking must exist in the calendar, anything else must not. So a retry, a
 * repeated run or two runs at once always end in the same, correct result.
 *
 * booking_sync keeps one row per (account, calendar UID). The UID survives
 * reschedules, so moving a booking updates the same calendar event.
 * Failures never break a booking; cron.php retries them.
 */
final class CalendarPush
{
    private const MAX_ATTEMPTS = 12;

    /**
     * Bring the calendars in line after a booking was created, confirmed,
     * moved or cancelled. Returns the booking, reloaded (it may now have a Meet link).
     */
    public static function booking(array $booking): array
    {
        try {
            self::process((string) $booking['ics_uid'], (int) $booking['user_id']);
        } catch (Throwable $e) {
            log_message('sync', "Calendar push for booking #{$booking['id']} failed: " . $e->getMessage());
        }
        return BookingService::find((int) $booking['id']) ?? $booking;
    }

    /** Retry what is due (cron). @return array{done:int, failed:int} */
    public static function retryDue(int $budget = 60): array
    {
        $start = time();
        $stats = ['done' => 0, 'failed' => 0];
        foreach (Database::fetchAll(
            "SELECT DISTINCT s.ics_uid, s.user_id FROM booking_sync s JOIN calendar_accounts a ON a.id = s.account_id AND a.status <> 'expired'
              WHERE s.status = 'pending' AND s.next_attempt_at <= UTC_TIMESTAMP() ORDER BY s.next_attempt_at LIMIT 200"
        ) as $r) {
            if (time() - $start > $budget) {
                break;
            }
            try {
                $res = self::process($r['ics_uid'], (int) $r['user_id'], true);
                $stats['done'] += $res['ok'];
                $stats['failed'] += $res['failed'];
            } catch (Throwable $e) {
                $stats['failed']++;
                log_message('sync', 'Calendar push retry failed: ' . $e->getMessage());
            }
        }
        return $stats;
    }

    /** Queue this account's upcoming confirmed bookings (button on the calendars page). */
    public static function queueUpcoming(array $account): int
    {
        if (empty($account['push_calendar_id'])) {
            return 0;
        }
        return Database::execute(
            "INSERT IGNORE INTO booking_sync (account_id, calendar_id, user_id, ics_uid, status, next_attempt_at)
             SELECT ?, ?, user_id, ics_uid, 'pending', UTC_TIMESTAMP() FROM bookings
              WHERE user_id = ? AND status = 'confirmed' AND end_utc > UTC_TIMESTAMP()",
            [(int) $account['id'], (int) $account['push_calendar_id'], (int) $account['user_id']]
        );
    }

    /** @return array{ok:int, failed:int} */
    private static function process(string $icsUid, int $userId, bool $isRetry = false): array
    {
        $stats = ['ok' => 0, 'failed' => 0];
        // The provider that creates the video link goes first, so the others receive it too.
        $kind = (int) Database::value('SELECT et.auto_meet FROM bookings b JOIN event_types et ON et.id = b.event_type_id WHERE b.ics_uid = ? AND b.user_id = ? ORDER BY b.id DESC LIMIT 1', [$icsUid, $userId]);
        $accounts = Database::fetchAll('SELECT * FROM calendar_accounts WHERE user_id = ? ORDER BY method = ? DESC, id', [$userId, $kind === 2 ? 'microsoft' : 'google']);
        if (!$accounts) {
            return $stats;
        }
        $lock = 'sched_push_' . $icsUid;
        if ((int) Database::value('SELECT GET_LOCK(?, 12)', [$lock]) !== 1) {
            return $stats;   // another request is writing this booking right now
        }
        try {
            $rows = [];
            foreach (Database::fetchAll('SELECT * FROM booking_sync WHERE ics_uid = ? AND user_id = ?', [$icsUid, $userId]) as $r) {
                $rows[(int) $r['account_id']] = $r;
            }
            $liveId = Database::value("SELECT id FROM bookings WHERE ics_uid = ? AND user_id = ? AND status = 'confirmed' ORDER BY id DESC LIMIT 1", [$icsUid, $userId]);
            foreach ($accounts as $account) {
                $row = $rows[(int) $account['id']] ?? null;
                if ($row === null) {
                    if (!$liveId || empty($account['push_calendar_id'])) {
                        continue;   // nothing there and nothing to add
                    }
                    Database::execute(
                        "INSERT IGNORE INTO booking_sync (account_id, calendar_id, user_id, ics_uid, status, next_attempt_at) VALUES (?, ?, ?, ?, 'pending', UTC_TIMESTAMP())",
                        [(int) $account['id'], (int) $account['push_calendar_id'], $userId, $icsUid]
                    );
                    $row = Database::fetch('SELECT * FROM booking_sync WHERE account_id = ? AND ics_uid = ?', [(int) $account['id'], $icsUid]);
                } elseif ($isRetry && $row['status'] !== 'pending') {
                    continue;   // this account is already up to date
                }
                // The state changed: what was synced before is outdated until the call succeeds.
                Database::execute("UPDATE booking_sync SET status = 'pending' WHERE id = ?", [(int) $row['id']]);
                if ($account['status'] === 'expired') {
                    continue;   // waits for the reconnect
                }
                try {
                    self::apply($account, $row, $liveId ? (int) $liveId : null, $isRetry);
                    $stats['ok']++;
                } catch (Throwable $e) {
                    $stats['failed']++;
                    self::failed($account, $row, $e);
                }
            }
        } finally {
            Database::value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        return $stats;
    }

    private static function apply(array &$account, array $row, ?int $bookingId, bool $isRetry): void
    {
        $method = $account['method'];
        $svc    = CalendarAccounts::service($method);
        $cal    = Database::fetch('SELECT * FROM external_calendars WHERE id = ?', [(int) $row['calendar_id']]);
        $ref    = $cal ? decrypt_secret($cal['url_enc']) : '';

        if ($bookingId !== null && $ref === '' && !empty($account['push_calendar_id'])) {
            // The calendar it lived in is gone: use the one chosen now.
            $cal = Database::fetch('SELECT * FROM external_calendars WHERE id = ?', [(int) $account['push_calendar_id']]);
            $ref = $cal ? decrypt_secret($cal['url_enc']) : '';
            $row['remote_id'] = null;
            Database::execute('UPDATE booking_sync SET calendar_id = ?, remote_id = NULL WHERE id = ?', [$cal ? (int) $cal['id'] : null, (int) $row['id']]);
        }
        $waitForMeet = false;

        if ($bookingId === null) {
            if ($row['remote_id'] !== null && $ref !== '') {
                $method === 'caldav' ? CalDavService::deleteEvent($account, $row['remote_id']) : $svc::deleteEvent($account, $ref, $row['remote_id']);
            }
            Database::execute("UPDATE booking_sync SET status = 'deleted', remote_id = NULL, last_error = NULL, attempts = 0 WHERE id = ?", [(int) $row['id']]);
        } else {
            if ($ref === '') {
                throw new RuntimeException('The calendar that receives bookings no longer exists. Choose another one.');
            }
            $b = BookingService::find($bookingId);
            if ($method !== 'caldav') {
                $kind     = (int) ($b['auto_meet'] ?? 0);
                $wantMeet = empty($b['meet_url'])
                    && (($method === 'google' && $kind === 1) || ($method === 'microsoft' && $kind === 2 && (int) $cal['online_meetings'] === 1));
                $res = $svc::upsertEvent($account, $ref, $b, $row['remote_id'], $wantMeet);
                if ($method === 'microsoft' && !$wantMeet && $res['meet'] !== null && $res['meet'] !== $b['meet_url'] && is_teams_url((string) $b['meet_url'])) {
                    // The event had been deleted in Outlook and got a new Teams room.
                    Database::execute('UPDATE bookings SET meet_url = ? WHERE id = ?', [$res['meet'], $bookingId]);
                    if ($isRetry) {
                        Notifier::meetingLinkReady(BookingService::find($bookingId));
                    }
                }
                $remote = $res['id'];
                Database::execute('UPDATE booking_sync SET remote_id = ? WHERE id = ?', [$remote, (int) $row['id']]);
                if ($wantMeet && $res['meet'] !== null) {
                    Database::execute('UPDATE bookings SET meet_url = ?, ics_sequence = ics_sequence + ? WHERE id = ?', [$res['meet'], $isRetry ? 1 : 0, $bookingId]);
                    if ($isRetry) {   // the confirmation went out without the link
                        Notifier::meetingLinkReady(BookingService::find($bookingId));
                    }
                } elseif ($wantMeet) {
                    $waitForMeet = (int) $row['attempts'] < 3;   // the event itself is fine; ask again shortly
                }
            } else {
                $remote = CalDavService::putEvent($account, $ref, $b, $row['remote_id']);
            }
            Database::execute(
                "UPDATE booking_sync SET status = ?, remote_id = ?, last_error = NULL, attempts = ?, synced_at = UTC_TIMESTAMP(), next_attempt_at = UTC_TIMESTAMP() + INTERVAL 5 MINUTE WHERE id = ?",
                [$waitForMeet ? 'pending' : 'synced', $remote, $waitForMeet ? (int) $row['attempts'] + 1 : 0, (int) $row['id']]
            );
        }
        // Our own event must not linger in the busy-time cache.
        Database::execute('DELETE FROM external_events WHERE user_id = ? AND (uid = ? OR uid LIKE ?)', [(int) $row['user_id'], $row['ics_uid'], $row['ics_uid'] . '@%']);
        if ($account['status'] !== 'connected') {
            CalendarAccounts::markOk($account);
        }
    }

    private static function failed(array &$account, array $row, Throwable $e): void
    {
        $attempts = (int) $row['attempts'] + 1;
        $give     = $attempts >= self::MAX_ATTEMPTS;
        Database::execute(
            'UPDATE booking_sync SET status = ?, attempts = ?, last_error = ?, next_attempt_at = UTC_TIMESTAMP() + INTERVAL ? MINUTE WHERE id = ?',
            [$give ? 'failed' : 'pending', $attempts, mb_substr($e->getMessage(), 0, 500), min(360, 5 * 2 ** min($attempts, 7)), (int) $row['id']]
        );
        CalendarAccounts::markFailed($account, $e);
        if ($give) {
            Inbox::add((int) $row['user_id'], 'sync_error', 'A booking could not be added to your calendar', $e->getMessage(), url('admin/calendars.php'));
        }
    }
}
