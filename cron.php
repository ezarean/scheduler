<?php
/**
 * Background jobs. Add in cPanel → Cron Jobs, every 15 minutes:
 *
 *   php -q /home/USER/public_html/scheduler/cron.php >/dev/null 2>&1
 *     or, if your host only allows URLs:
 *   curl -fsS "https://example.com/scheduler/cron.php?token=YOUR_CRON_TOKEN" >/dev/null
 *
 * 1. Writes waiting bookings to Google / Microsoft / iCloud, then syncs calendars that are due.
 * 2. Sends reminder emails at the intervals in Notifications → Reminders,
 *    each (booking, interval) exactly once (sent_reminders table).
 * 3. Housekeeping.
 *
 * Over HTTP it requires the secret cron token from Settings → Reminders.
 */
declare(strict_types=1);
define('SKIP_SESSION', true);
require __DIR__ . '/app/bootstrap.php';

$cli = PHP_SAPI === 'cli';
if (!$cli) {
    guard_token_guessing();
    $token    = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
    $expected = (string) setting('cron_token_hash', '');
    if ($expected === '' || !preg_match('/^[A-Za-z0-9_-]{20,128}$/', $token) || !hash_equals($expected, token_hash($token))) {
        note_bad_token();
        http_response_code(404);
        exit('Not found');
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    ignore_user_abort(true);
}

$lock = fopen(STORAGE_DIR . '/cron.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Another cron run is still in progress.\n");
}
@set_time_limit(300);
$out = [];

// ---- 1. External calendars --------------------------------------------
try {
    $push  = CalendarPush::retryDue(60);
    $out[] = "calendar push: {$push['done']} written, {$push['failed']} failed";
} catch (Throwable $e) {
    $out[] = 'calendar push: ERROR ' . $e->getMessage();
}
try {
    $sync = CalendarSync::syncDue(150);
    $out[] = "calendars: {$sync['synced']} synced, {$sync['failed']} failed" . ($sync['skipped'] ? ", {$sync['skipped']} postponed" : '');
} catch (Throwable $e) {
    $out[] = 'calendars: ERROR ' . $e->getMessage();
}

// ---- 2. Reminders -------------------------------------------------------
$offsets = reminder_offsets();
if (!$offsets) {
    $out[] = 'reminders: off';
} else {
    $sent = $skipped = $failed = 0;
    $rows = Database::fetchAll(
        BookingService::SELECT . " WHERE b.status = 'confirmed' AND b.start_utc > UTC_TIMESTAMP()
          AND b.start_utc <= (UTC_TIMESTAMP() + INTERVAL ? MINUTE) ORDER BY b.start_utc LIMIT 500",
        [max($offsets)]
    );
    $now = time();
    foreach ($rows as $b) {
        $start   = strtotime($b['start_utc'] . ' UTC');
        $created = strtotime($b['created_at'] . ' UTC');
        $done    = array_map('intval', array_column(Database::fetchAll('SELECT offset_minutes FROM sent_reminders WHERE booking_id = ?', [(int) $b['id']]), 'offset_minutes'));
        // Intervals whose moment has arrived and that were not handled yet.
        $due = array_values(array_filter($offsets, static fn ($o) => $start - $o * 60 <= $now && !in_array($o, $done, true)));
        if (!$due) {
            continue;
        }
        $closest = min($due);
        $mark = static function (int $o, string $status) use ($b): int {
            return Database::execute('INSERT IGNORE INTO sent_reminders (booking_id, offset_minutes, status) VALUES (?, ?, ?)', [(int) $b['id'], $o, $status]);
        };
        // Older intervals that were missed (e.g. booked late, cron paused) are skipped:
        // only the closest one is sent, so a client never gets a burst of reminders.
        foreach ($due as $o) {
            if ($o !== $closest) {
                $mark($o, 'skipped') && $skipped++;
            }
        }
        // Don't remind about a meeting booked only shortly before this interval.
        if ($created > $start - $closest * 60 - 15 * 60) {
            $mark($closest, 'skipped') && $skipped++;
            continue;
        }
        if ($mark($closest, 'sent') !== 1) {
            continue;   // another run claimed it
        }
        if (Notifier::reminder($b, $closest)) {
            $sent++;
        } else {
            $failed++;
            Database::execute("UPDATE sent_reminders SET status = 'failed' WHERE booking_id = ? AND offset_minutes = ?", [(int) $b['id'], $closest]);
            log_message('cron', "Reminder ({$closest} min) for booking #{$b['id']} could not be sent (see mail.log).");
        }
    }
    $out[] = "reminders (" . implode('/', array_map('fmt_offset', $offsets)) . "): {$sent} sent, {$skipped} skipped" . ($failed ? ", {$failed} failed" : '');
}

// ---- 3. Housekeeping ----------------------------------------------------
$out[] = 'cleanup: ' . Database::execute('DELETE FROM rate_limits WHERE hit_at < (UTC_TIMESTAMP() - INTERVAL 1 DAY)') . ' rate-limit rows, '
       . Database::execute('DELETE FROM login_attempts WHERE attempted_at < (UTC_TIMESTAMP() - INTERVAL 30 DAY)') . ' login attempts, '
       . Inbox::prune() . ' old notifications';

setting_set('cron_last_run', gmdate('Y-m-d H:i:s'));
log_message('cron', implode(' | ', $out));
flock($lock, LOCK_UN);
fclose($lock);
echo '[' . gmdate('Y-m-d H:i:s') . " UTC]\n" . implode("\n", $out) . "\n";
