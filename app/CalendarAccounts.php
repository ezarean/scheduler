<?php
declare(strict_types=1);

/**
 * Two-way calendar connections (Google, Microsoft, Apple iCloud).
 * One row per connected account; its calendars are external_calendars rows.
 */
final class CalendarAccounts
{
    public const MAX_PER_USER = 5;

    /** method => [service class, name, provider key (icon, filter)] */
    private const METHODS = [
        'google'    => [GoogleCalendarService::class, 'Google', 'google'],
        'microsoft' => [MicrosoftCalendarService::class, 'Microsoft', 'microsoft'],
        'caldav'    => [CalDavService::class, 'iCloud', 'apple'],
    ];

    /** @return class-string service that talks to this provider */
    public static function service(string $method): string
    {
        return self::METHODS[$method][0];
    }

    public static function name(string $method): string
    {
        return self::METHODS[$method][1];
    }

    public static function provider(string $method): string
    {
        return self::METHODS[$method][2];
    }

    public static function forUser(int $userId): array
    {
        return Database::fetchAll('SELECT * FROM calendar_accounts WHERE user_id = ? ORDER BY created_at, id', [$userId]);
    }

    public static function find(int $id): ?array
    {
        return Database::fetch('SELECT * FROM calendar_accounts WHERE id = ?', [$id]);
    }

    public static function email(array $account): string
    {
        return decrypt_secret($account['email_enc']);
    }

    /** Insert or refresh the connection for this email. Returns the account id. */
    public static function save(int $userId, string $method, string $email, array $data): int
    {
        $hash = token_hash(strtolower($email));
        $data += ['status' => 'connected', 'last_error' => null, 'last_checked_at' => gmdate('Y-m-d H:i:s')];
        $id = (int) Database::value('SELECT id FROM calendar_accounts WHERE user_id = ? AND method = ? AND email_hash = ?', [$userId, $method, $hash]);
        if ($id) {
            Database::update('calendar_accounts', $data, 'id = :id', ['id' => $id]);
            // Bookings that waited for the reconnect go out on the next run.
            Database::execute("UPDATE booking_sync SET attempts = 0, next_attempt_at = UTC_TIMESTAMP() WHERE account_id = ? AND status IN ('pending', 'failed')", [$id]);
            return $id;
        }
        if ((int) Database::value('SELECT COUNT(*) FROM calendar_accounts WHERE user_id = ?', [$userId]) >= self::MAX_PER_USER) {
            throw new InvalidArgumentException('You can connect up to ' . self::MAX_PER_USER . ' accounts.');
        }
        return Database::insert('calendar_accounts', $data + ['user_id' => $userId, 'method' => $method, 'email_enc' => encrypt_secret($email), 'email_hash' => $hash]);
    }

    /**
     * Load the account's calendar list and add new calendars. On the first load,
     * calendars you own check for conflicts and the main one receives bookings.
     */
    public static function refreshCalendars(array &$account): int
    {
        $list   = self::service($account['method'])::listCalendars($account);
        $have   = array_column(Database::fetchAll('SELECT id, url_hash FROM external_calendars WHERE account_id = ?', [(int) $account['id']]), 'id', 'url_hash');
        $first  = !$have;
        $target = null;
        $seen   = [];
        foreach (array_slice($list, 0, 60) as $c) {
            $hash = self::refHash($account, $c['ref']);
            $seen[$hash] = true;
            $color = preg_match('/^#[0-9A-Fa-f]{6}$/', $c['color']) ? strtoupper($c['color']) : '#64748B';
            if (isset($have[$hash])) {
                Database::update('external_calendars', ['label' => mb_substr($c['name'], 0, 100), 'can_write' => $c['writable'] ? 1 : 0, 'online_meetings' => ($c['meetings'] ?? false) ? 1 : 0], 'id = :id', ['id' => (int) $have[$hash]]);
                continue;
            }
            $on = $first && $c['own'] ? 1 : 0;
            $id = Database::insert('external_calendars', [
                'user_id' => (int) $account['user_id'], 'account_id' => (int) $account['id'], 'method' => $account['method'],
                'provider' => self::provider($account['method']), 'label' => mb_substr($c['name'], 0, 100), 'color' => $color,
                'url_enc' => encrypt_secret($c['ref']), 'url_hash' => $hash, 'url_hint' => '',
                'can_write' => $c['writable'] ? 1 : 0, 'online_meetings' => ($c['meetings'] ?? false) ? 1 : 0, 'block_conflicts' => $on, 'show_on_calendar' => $on, 'is_active' => $on,
            ]);
            if ($first && $c['writable'] && $target === null) {
                $target = $id;
            }
        }
        // Deleted at the provider: drop the cached copy.
        foreach (array_diff_key($have, $seen) as $goneId) {
            Database::execute('DELETE FROM external_calendars WHERE id = ?', [(int) $goneId]);
        }
        if ($target !== null) {
            self::setTarget($account, $target);
        }
        return count($list);
    }

    /** Choose the calendar that receives bookings (0 = none). */
    public static function setTarget(array $account, int $calendarId): void
    {
        if ($calendarId && !Database::value('SELECT id FROM external_calendars WHERE id = ? AND account_id = ? AND can_write = 1', [$calendarId, (int) $account['id']])) {
            throw new InvalidArgumentException('That calendar cannot receive bookings.');
        }
        Database::update('calendar_accounts', ['push_calendar_id' => $calendarId ?: null], 'id = :id', ['id' => (int) $account['id']]);
    }

    /** Check the saved sign-in against the provider. Throws on failure. */
    public static function test(array &$account): void
    {
        try {
            self::service($account['method'])::test($account);
            self::markOk($account);
        } catch (Throwable $e) {
            self::markFailed($account, $e);
            throw $e;
        }
    }

    public static function markOk(array &$account): void
    {
        Database::execute("UPDATE calendar_accounts SET status = 'connected', last_error = NULL, last_checked_at = UTC_TIMESTAMP() WHERE id = ?", [(int) $account['id']]);
        $account['status'] = 'connected';
    }

    /** Record a failure; the owner gets one bell alert when a sign-in stops working. */
    public static function markFailed(array &$account, Throwable $e): void
    {
        $status = $e instanceof CalendarAuthException ? 'expired' : 'error';
        $msg    = mb_substr($e->getMessage(), 0, 500);
        $was    = (string) Database::value('SELECT status FROM calendar_accounts WHERE id = ?', [(int) $account['id']]);
        Database::execute('UPDATE calendar_accounts SET status = ?, last_error = ?, last_checked_at = UTC_TIMESTAMP() WHERE id = ?', [$status, $msg, (int) $account['id']]);
        log_message('sync', "Account #{$account['id']} ({$account['method']}) {$status}: {$msg}");
        if ($status === 'expired' && $was !== 'expired') {
            Inbox::add((int) $account['user_id'], 'sync_error', self::name($account['method']) . ' calendar needs reconnecting', $msg, url('admin/calendars.php'));
        }
        $account['status'] = $status;
    }

    /** Remove the connection. Events already written to the calendar stay there. */
    public static function disconnect(array $account): void
    {
        if ($account['method'] !== 'caldav') {
            self::service($account['method'])::revoke($account);
        }
        Database::execute('DELETE FROM calendar_accounts WHERE id = ?', [(int) $account['id']]);   // calendars, cache and queue cascade
    }

    /**
     * Can this host's bookings get a video link right now? ($kind: 1 = Meet, 2 = Teams)
     * Returns '' if yes, 'account' if nothing suitable is connected, 'plan' if the
     * connected Microsoft account cannot create Teams meetings.
     */
    public static function meetingProblem(int $userId, int $kind): string
    {
        $rows = Database::fetchAll(
            "SELECT c.online_meetings FROM calendar_accounts a JOIN external_calendars c ON c.id = a.push_calendar_id
              WHERE a.user_id = ? AND a.method = ? AND a.status <> 'expired'", [$userId, $kind === 2 ? 'microsoft' : 'google']
        );
        if (!$rows) {
            return 'account';
        }
        return $kind === 2 && !in_array(1, array_map('intval', array_column($rows, 'online_meetings')), true) ? 'plan' : '';
    }

    private static function refHash(array $account, string $ref): string
    {
        return token_hash($account['method'] . '|' . (int) $account['id'] . '|' . $ref);
    }
}
