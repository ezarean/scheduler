<?php
declare(strict_types=1);

/**
 * Inbound sync of external calendars into external_events: .ics feeds,
 * Google and Microsoft (OAuth), iCloud (CalDAV) and uploaded files.
 *
 * - URLs are stored encrypted; fetched through the SSRF-safe HttpClient.
 * - A successful sync atomically replaces the calendar's cached events.
 * - A failed sync keeps the previous cache (stale fallback), records the
 *   error and notifies the owner once (not on every retry).
 */
final class CalendarSync
{
    public const MAX_PER_USER = 10;
    private const PAST_DAYS = 31;

    /** Guess the provider from a feed URL. */
    public static function detectProvider(string $url): string
    {
        $host = strtolower((string) parse_url(preg_replace('#^webcals?://#i', 'https://', trim($url)) ?? '', PHP_URL_HOST));
        return match (true) {
            str_ends_with($host, 'google.com') || str_ends_with($host, 'googleusercontent.com') => 'google',
            str_contains($host, 'outlook') || str_contains($host, 'office365') || str_ends_with($host, 'office.com') || str_ends_with($host, 'live.com') => 'microsoft',
            str_ends_with($host, 'icloud.com') || str_ends_with($host, 'me.com') => 'apple',
            default => 'other',
        };
    }

    /** "calendar.google.com/…3f9a2c" — safe to display, never the secret. */
    public static function hint(string $url): string
    {
        $p = parse_url($url);
        $tail = substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($p['path'] ?? '') . (string) ($p['query'] ?? '')), -6);
        return mb_substr(($p['host'] ?? '') . '/…' . $tail, 0, 120);
    }

    /** Validate and normalize a user-entered feed URL (webcal → https, SSRF checks). */
    public static function normalize(string $url): string
    {
        $url = HttpClient::normalizeUrl($url);
        HttpClient::resolveSafe((string) parse_url($url, PHP_URL_HOST));   // DNS must resolve to public IPs
        return $url;
    }

    /** Sync one calendar row. Returns ['ok' => bool, 'count' => int, 'error' => ?string]. */
    public static function sync(array $cal): array
    {
        $calId = (int) $cal['id'];
        $owner = Database::fetch('SELECT id, name, timezone FROM users WHERE id = ?', [(int) $cal['user_id']]);
        try {
            $tz   = user_tz($owner);
            $from = new DateTimeImmutable('-' . self::PAST_DAYS . ' days', new DateTimeZone('UTC'));
            $to   = new DateTimeImmutable('+' . self::futureDays((int) $cal['user_id']) . ' days', new DateTimeZone('UTC'));
            [$events, $note] = self::fetchEvents($cal, $from, $to, $tz);
            self::store($cal, $events, $note);
            return ['ok' => true, 'count' => count($events), 'error' => null];
        } catch (Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 500);
            Database::execute(
                "UPDATE external_calendars SET last_synced_at = UTC_TIMESTAMP(), last_status = 'error', last_error = ? WHERE id = ?",
                [$msg, $calId]
            );
            log_message('sync', "Calendar #{$calId} failed: {$msg}");
            // A dead sign-in is reported once for the whole account (CalendarAccounts::markFailed).
            if (!$e instanceof CalendarAuthException && ($cal['last_status'] ?? '') !== 'error') {   // alert once, not on every retry
                Inbox::add((int) $cal['user_id'], 'sync_error', 'Calendar sync failed: ' . $cal['label'], $msg, url('admin/calendars.php'));
            }
            return ['ok' => false, 'count' => (int) ($cal['event_count'] ?? 0), 'error' => $msg];
        }
    }

    /**
     * Read a calendar through its connection method.
     * @return array{0: array, 1: ?string} [events, note for the owner]
     */
    private static function fetchEvents(array $cal, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeZone $tz, int $timeout = 20): array
    {
        $ref = decrypt_secret($cal['url_enc']);
        if ($cal['method'] === 'upload') {
            throw new RuntimeException('Uploaded files do not sync. Use "Replace file" to update them.');
        }
        if ($ref === '') {
            throw new RuntimeException('The saved address could not be decrypted (was app_key changed?). Remove and re-add this calendar.');
        }
        if ($cal['account_id'] !== null) {
            $account = CalendarAccounts::find((int) $cal['account_id']);
            if (!$account) {
                throw new RuntimeException('The account for this calendar is no longer connected.');
            }
            try {
                $events = CalendarAccounts::service($cal['method'])::fetchEvents($account, $ref, $from, $to, $tz, $timeout);
            } catch (Throwable $e) {
                CalendarAccounts::markFailed($account, $e);
                throw $e;
            }
            if ($account['status'] !== 'connected') {
                CalendarAccounts::markOk($account);
            }
            return [self::withoutOwnBookings((int) $cal['user_id'], $events), null];
        }

        $parser = new IcsParser($tz);
        $events = $parser->parse(self::download($ref, $timeout), $from, $to);
        return [self::withoutOwnBookings((int) $cal['user_id'], $events), self::note($parser)];
    }

    private static function note(IcsParser $parser): ?string
    {
        return $parser->warnings() ? mb_substr('Note: ' . implode(' ', array_unique($parser->warnings())), 0, 500) : null;
    }

    /** Fetch a feed URL and make sure it is a calendar. Also used by "Test connection". */
    public static function download(string $url, int $timeout = 20): string
    {
        $res = HttpClient::get($url, $timeout);
        if ($res['status'] === 401 || $res['status'] === 403) {
            throw new RuntimeException("Access denied (HTTP {$res['status']}). Use the secret/public iCal address, not the normal calendar link.");
        }
        if ($res['status'] === 404 || $res['status'] === 410) {
            throw new RuntimeException("The calendar was not found (HTTP {$res['status']}). It may have been reset; copy the address again.");
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException("The server answered HTTP {$res['status']}.");
        }
        if (!str_contains(substr($res['body'], 0, 4096), 'BEGIN:VCALENDAR')) {
            throw new RuntimeException('This address did not return a calendar (.ics) file. Copy the "iCal" / "ICS" link, not the web page link.');
        }
        return $res['body'];
    }

    /**
     * Our own bookings come back when we read a calendar we also write to. They are
     * dropped, because the booking itself already blocks the time (and stops blocking
     * it when cancelled). One exception: if you dragged the event to another time in
     * your calendar, that new time stays busy.
     */
    private static function withoutOwnBookings(int $userId, array $events): array
    {
        $uids = [];
        foreach ($events as $e) {
            if (preg_match('/^([a-f0-9]{32})(?:@|$)/', $e['uid'], $m)) {
                $uids[$m[1]] = [];
            }
        }
        if (!$uids) {
            return $events;
        }
        $known = [];
        foreach (array_chunk(array_keys($uids), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Database::fetchAll("SELECT ics_uid, status, start_utc, end_utc FROM bookings WHERE user_id = ? AND ics_uid IN ({$in})", array_merge([$userId], $chunk)) as $b) {
                $known[$b['ics_uid']] ??= null;
                if (in_array($b['status'], ['pending', 'confirmed'], true)) {
                    $known[$b['ics_uid']] = $b['start_utc'] . '|' . $b['end_utc'];
                }
            }
        }
        return array_values(array_filter($events, static function ($e) use ($known): bool {
            $uid = substr($e['uid'], 0, 32);
            if (!array_key_exists($uid, $known)) {
                return true;
            }
            return $known[$uid] !== null && $known[$uid] !== $e['start']->format('Y-m-d H:i:s') . '|' . $e['end']->format('Y-m-d H:i:s');
        }));
    }

    /** Replace a calendar's cached events in one step and mark it healthy. */
    private static function store(array $cal, array $events, ?string $note): void
    {
        $calId = (int) $cal['id'];
        Database::transaction(function () use ($calId, $cal, $events, $note): void {
            Database::execute('DELETE FROM external_events WHERE calendar_id = ?', [$calId]);
            foreach (array_chunk($events, 200) as $chunk) {
                $place = [];
                $vals  = [];
                foreach ($chunk as $e) {
                    $place[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
                    array_push($vals, $calId, (int) $cal['user_id'], $e['uid'], $e['summary'], $e['location'],
                        $e['start']->format('Y-m-d H:i:s'), max($e['end'], $e['start'])->format('Y-m-d H:i:s'), $e['all_day'] ? 1 : 0, $e['busy'] ? 1 : 0);
                }
                Database::execute(
                    'INSERT INTO external_events (calendar_id, user_id, uid, summary, location, start_utc, end_utc, all_day, is_busy) VALUES ' . implode(', ', $place),
                    $vals
                );
            }
            Database::execute(
                "UPDATE external_calendars SET last_synced_at = UTC_TIMESTAMP(), last_success_at = UTC_TIMESTAMP(),
                        last_status = 'ok', last_error = ?, event_count = ? WHERE id = ?",
                [$note, count($events), $calId]
            );
        });
    }

    /** Import an uploaded .ics file into a calendar row (method 'upload'). Returns the event count. */
    public static function importFile(array $cal, string $ics): int
    {
        $owner  = Database::fetch('SELECT id, name, timezone FROM users WHERE id = ?', [(int) $cal['user_id']]);
        $utc    = new DateTimeZone('UTC');
        $parser = new IcsParser(user_tz($owner));
        // No later refresh, so repeating events are expanded two years ahead.
        $events = $parser->parse($ics, new DateTimeImmutable('-' . self::PAST_DAYS . ' days', $utc), new DateTimeImmutable('+731 days', $utc));
        $events = self::withoutOwnBookings((int) $cal['user_id'], $events);
        self::store($cal, $events, self::note($parser));
        return count($events);
    }

    /**
     * Last look before a booking is saved: ask Google / Microsoft / iCloud directly whether the
     * time is still free, because the cached copy can be up to 15 minutes old.
     * If a provider is slow or down, the cached copy decides.
     */
    public static function isBusyNow(int $userId, int $start, int $end): bool
    {
        $deadline = microtime(true) + 6;
        $utc = new DateTimeZone('UTC');
        $tz  = user_tz(Database::fetch('SELECT id, timezone FROM users WHERE id = ?', [$userId]));
        foreach (Database::fetchAll(
            "SELECT c.* FROM external_calendars c JOIN calendar_accounts a ON a.id = c.account_id AND a.status = 'connected'
              WHERE c.user_id = ? AND c.is_active = 1 AND c.block_conflicts = 1 LIMIT 8", [$userId]
        ) as $cal) {
            if (microtime(true) > $deadline) {
                break;
            }
            try {
                [$events] = self::fetchEvents($cal, new DateTimeImmutable('@' . ($start - 86400), $utc), new DateTimeImmutable('@' . ($end + 86400), $utc), $tz, 5);
            } catch (Throwable) {
                continue;
            }
            foreach ($events as $e) {
                if ($e['busy'] && $e['start']->getTimestamp() < $end && max($e['end']->getTimestamp(), $e['start']->getTimestamp() + 60) > $start) {
                    self::sync($cal);   // so the time disappears from the booking page too
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Sync calendars that are due (used by cron.php). Stops after $budget seconds.
     * @return array{synced:int, failed:int, skipped:int}
     */
    public static function syncDue(int $budget = 120): array
    {
        $interval = max(5, setting_int('sync_interval_minutes', 15));
        $rows = Database::fetchAll(
            'SELECT c.* FROM external_calendars c JOIN users u ON u.id = c.user_id AND u.is_active = 1
              WHERE c.is_active = 1 AND c.method <> \'upload\'
                AND (c.account_id IS NULL OR (SELECT a.status FROM calendar_accounts a WHERE a.id = c.account_id) <> \'expired\')
                AND (c.last_synced_at IS NULL OR c.last_synced_at <= (UTC_TIMESTAMP() - INTERVAL ? MINUTE))
              ORDER BY c.last_synced_at IS NOT NULL, c.last_synced_at LIMIT 100',
            [$interval - 1]
        );
        $start = time();
        $stats = ['synced' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($rows as $cal) {
            if (time() - $start > $budget) {
                $stats['skipped']++;
                continue;
            }
            self::sync($cal)['ok'] ? $stats['synced']++ : $stats['failed']++;
        }
        setting_set('sync_last_run', gmdate('Y-m-d H:i:s'));
        return $stats;
    }

    /** How far ahead to cache: the owner's longest booking window (min 90, max 730 days). */
    private static function futureDays(int $userId): int
    {
        $max = (int) Database::value('SELECT MAX(max_days_ahead) FROM event_types WHERE user_id = ? AND is_active = 1', [$userId]);
        return max(90, min(730, $max + 2));
    }
}
