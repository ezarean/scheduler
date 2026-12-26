<?php
declare(strict_types=1);

/**
 * Availability engine.
 *
 * v2: each event type uses either the host's default weekly hours or its own
 * schedule (event_availability_rules). Vacations / busy windows and ALL of the
 * host's live bookings (across every event type) always block time, so a host
 * is never double-booked.
 *
 * Turns weekly rules + date overrides (host-local wall-clock times) into
 * concrete UTC slots, then removes anything that collides with existing
 * live bookings (including buffers), the minimum-notice period, or the
 * booking window. All math is done on Unix timestamps for speed; every
 * local → UTC conversion goes through DateTimeZone, so PST/PDT is exact.
 *
 *   $svc   = new SlotService($eventType);
 *   $days  = $svc->availableDays(2027, 1, new DateTimeZone('Europe/Berlin'));  // ['2027-01-05', ...]
 *   $slots = $svc->slotsForDate('2027-01-05', new DateTimeZone('Europe/Berlin')); // [1799168400, ...]
 *   $ok    = $svc->isSlotAvailable($startTs);
 */
final class SlotService
{
    private DateTimeZone $hostTz;
    private int $userId;

    /**
     * @param array    $event          event_types row
     * @param int|null $excludeBooking booking being rescheduled (does not block itself)
     * @param bool     $adminOverride  ignore minimum notice and booking window (admin reschedules)
     */
    public function __construct(
        private array $event,
        private ?int $excludeBooking = null,
        private bool $adminOverride = false
    ) {
        $this->userId = (int) $event['user_id'];
        // Slots are computed in the event OWNER's timezone (not the viewer's).
        $owner        = Database::fetch('SELECT timezone FROM users WHERE id = ?', [$this->userId]);
        $this->hostTz = user_tz($owner);
    }

    public function event(): array
    {
        return $this->event;
    }

    /** Active event type by slug, or null. */
    public static function findEvent(string $slug, bool $activeOnly = true): ?array
    {
        if (!preg_match('/^[a-z0-9-]{1,80}$/', $slug)) {
            return null;
        }
        // Public bookings also require the owner's account to be active.
        return Database::fetch(
            'SELECT et.* FROM event_types et JOIN users u ON u.id = et.user_id
              WHERE et.slug = ?' . ($activeOnly ? ' AND et.is_active = 1 AND u.is_active = 1' : '') . ' LIMIT 1',
            [$slug]
        );
    }

    /** Dates (Y-m-d, in $clientTz) in the given month that have at least one open slot. */
    public function availableDays(int $year, int $month, DateTimeZone $clientTz): array
    {
        $from = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $clientTz);
        $to   = $from->modify('first day of next month');

        $days = [];
        foreach ($this->slotsBetween($from->getTimestamp(), $to->getTimestamp()) as $ts) {
            $days[(new DateTimeImmutable('@' . $ts))->setTimezone($clientTz)->format('Y-m-d')] = true;
        }
        return array_keys($days);
    }

    /** Open slot start timestamps (UTC) for one calendar date in $clientTz. */
    public function slotsForDate(string $date, DateTimeZone $clientTz): array
    {
        $from = new DateTimeImmutable($date . ' 00:00:00', $clientTz);
        $to   = $from->modify('+1 day');
        return $this->slotsBetween($from->getTimestamp(), $to->getTimestamp());
    }

    /** Is this exact start time one we would offer right now? */
    public function isSlotAvailable(int $startTs): bool
    {
        return in_array($startTs, $this->slotsBetween($startTs - 86400, $startTs + 86400), true);
    }

    /** Can the event be booked as far as $year-$month (for calendar navigation)? */
    public function lastBookableTs(): int
    {
        return $this->windowEnd();
    }

    // =================================================================
    // Core algorithm
    // =================================================================

    /** All open slot starts with $from <= start < $to. */
    public function slotsBetween(int $from, int $to): array
    {
        $duration = (int) $this->event['duration_minutes'] * 60;
        $before   = (int) $this->event['buffer_before_minutes'] * 60;
        $after    = (int) $this->event['buffer_after_minutes'] * 60;
        $step     = max(5, (int) ($this->event['slot_interval_minutes'] ?: $this->event['duration_minutes'])) * 60;

        $earliest = $this->adminOverride ? time() : time() + (int) $this->event['min_notice_minutes'] * 60;
        $latest   = $this->windowEnd();

        $from = max($from, $earliest);
        $to   = min($to, $latest);
        if ($from >= $to) {
            return [];
        }

        $windows = $this->freeWindows($from - $duration, $to + $duration);
        $busy    = $this->busyRanges($from - $before - $duration, $to + $after + $duration);

        $slots = [];
        foreach ($windows as [$ws, $we]) {
            // Slots are aligned to the start of each working window.
            for ($s = $ws; $s + $duration <= $we; $s += $step) {
                if ($s < $from || $s >= $to) {
                    continue;
                }
                $blockStart = $s - $before;
                $blockEnd   = $s + $duration + $after;
                foreach ($busy as [$bs, $be]) {
                    if ($bs < $blockEnd && $be > $blockStart) {
                        continue 2;
                    }
                }
                $slots[] = $s;
            }
        }

        sort($slots);
        return array_values(array_unique($slots));
    }

    /** End of the booking window: start of (host today + max_days_ahead + 1). */
    private function windowEnd(): int
    {
        if ($this->adminOverride) {
            return time() + 2 * 365 * 86400;
        }
        $today = new DateTimeImmutable('today', $this->hostTz);
        return $today->modify('+' . ((int) $this->event['max_days_ahead'] + 1) . ' days')->getTimestamp();
    }

    /**
     * Working windows (UTC timestamps) overlapping [$from, $to), built from
     * weekly rules, custom-hour overrides, full-day blocks and busy windows.
     * @return array<array{0:int,1:int}>
     */
    private function freeWindows(int $from, int $to): array
    {
        $firstDay = (new DateTimeImmutable('@' . $from))->setTimezone($this->hostTz)->modify('-1 day')->format('Y-m-d');
        $lastDay  = (new DateTimeImmutable('@' . $to))->setTimezone($this->hostTz)->modify('+1 day')->format('Y-m-d');

        // Weekly hours: the event's own schedule, or the host's default schedule.
        $customSchedule = ($this->event['availability_mode'] ?? 'default') === 'custom';
        $rules = [];
        foreach (Database::fetchAll(
            $customSchedule
                ? 'SELECT day_of_week, start_time, end_time FROM event_availability_rules WHERE event_type_id = ? ORDER BY start_time'
                : 'SELECT day_of_week, start_time, end_time FROM availability_rules WHERE user_id = ? ORDER BY start_time',
            [$customSchedule ? (int) $this->event['id'] : $this->userId]
        ) as $r) {
            $rules[(int) $r['day_of_week']][] = [$r['start_time'], $r['end_time']];
        }

        $overrides = [];
        foreach (Database::fetchAll(
            'SELECT `date`, `type`, start_time, end_time FROM blocked_dates
              WHERE user_id = ? AND `date` BETWEEN ? AND ? ORDER BY start_time',
            [$this->userId, $firstDay, $lastDay]
        ) as $o) {
            $overrides[$o['date']][] = $o;
        }

        $windows = [];
        $day     = new DateTimeImmutable($firstDay . ' 00:00:00', $this->hostTz);
        $end     = new DateTimeImmutable($lastDay . ' 00:00:00', $this->hostTz);

        while ($day <= $end) {
            $date = $day->format('Y-m-d');
            $ovr  = $overrides[$date] ?? [];

            $fullDayOff = false;
            $custom     = [];
            $busy       = [];
            foreach ($ovr as $o) {
                if ($o['type'] === 'custom') {
                    $custom[] = [$o['start_time'], $o['end_time']];
                } elseif ($o['start_time'] === null) {
                    $fullDayOff = true;
                } else {
                    $busy[] = [$o['start_time'], $o['end_time']];
                }
            }

            if (!$fullDayOff) {
                // Date-specific "custom hours" replace the DEFAULT schedule. Events with
                // their own schedule keep it; vacations and busy windows always apply.
                $weekly = $rules[(int) $day->format('w')] ?? [];
                $ranges = ($custom && !$customSchedule) ? $custom : $weekly;
                $dayWindows = [];
                foreach ($ranges as [$s, $e]) {
                    $dayWindows[] = [$this->localTs($date, $s), $this->localTs($date, $e)];
                }
                foreach ($busy as [$s, $e]) {
                    $dayWindows = self::subtract($dayWindows, $this->localTs($date, $s), $this->localTs($date, $e));
                }
                foreach ($dayWindows as $w) {
                    if ($w[1] > $from && $w[0] < $to && $w[1] > $w[0]) {
                        $windows[] = $w;
                    }
                }
            }
            $day = $day->modify('+1 day');
        }

        usort($windows, static fn ($a, $b) => $a[0] <=> $b[0]);
        return self::merge($windows);
    }

    /** Buffered ranges of live bookings overlapping [$from, $to). */
    private function busyRanges(int $from, int $to): array
    {
        $rows = Database::fetchAll(
            'SELECT id, block_start_utc, block_end_utc FROM bookings
              WHERE user_id = ? AND status IN (\'pending\', \'confirmed\')
                AND block_start_utc < ? AND block_end_utc > ?',
            [$this->userId, gmdate('Y-m-d H:i:s', $to), gmdate('Y-m-d H:i:s', $from)]
        );
        $out = [];
        foreach ($rows as $r) {
            if ($this->excludeBooking !== null && (int) $r['id'] === $this->excludeBooking) {
                continue;
            }
            $out[] = [strtotime($r['block_start_utc'] . ' UTC'), strtotime($r['block_end_utc'] . ' UTC')];
        }

        // v3: busy events from connected external calendars that block conflicts.
        // (Cached by cron/Sync Now; a failed sync keeps the last good copy.)
        foreach (Database::fetchAll(
            'SELECT e.start_utc, e.end_utc FROM external_events e
               JOIN external_calendars c ON c.id = e.calendar_id AND c.block_conflicts = 1 AND c.is_active = 1
              WHERE e.user_id = ? AND e.is_busy = 1 AND e.start_utc < ? AND e.end_utc > ?',
            [$this->userId, gmdate('Y-m-d H:i:s', $to), gmdate('Y-m-d H:i:s', $from)]
        ) as $r) {
            $s = strtotime($r['start_utc'] . ' UTC');
            $e = strtotime($r['end_utc'] . ' UTC');
            $out[] = [$s, max($e, $s + 60)];   // zero-length events still block their minute
        }
        return $out;
    }

    /** Host-local "Y-m-d" + "H:i:s" (24:00:00 allowed = end of day) → UTC timestamp. */
    private function localTs(string $date, string $time): int
    {
        if (str_starts_with($time, '24:')) {
            return (new DateTimeImmutable($date . ' 00:00:00', $this->hostTz))->modify('+1 day')->getTimestamp();
        }
        return (new DateTimeImmutable($date . ' ' . $time, $this->hostTz))->getTimestamp();
    }

    /** Remove [$cs, $ce) from a list of ranges. */
    private static function subtract(array $ranges, int $cs, int $ce): array
    {
        $out = [];
        foreach ($ranges as [$s, $e]) {
            if ($ce <= $s || $cs >= $e) {
                $out[] = [$s, $e];
                continue;
            }
            if ($cs > $s) {
                $out[] = [$s, $cs];
            }
            if ($ce < $e) {
                $out[] = [$ce, $e];
            }
        }
        return $out;
    }

    /** Merge overlapping/adjacent sorted ranges. */
    private static function merge(array $ranges): array
    {
        $out = [];
        foreach ($ranges as $r) {
            $last = count($out) - 1;
            if ($last >= 0 && $r[0] <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $r[1]);
            } else {
                $out[] = $r;
            }
        }
        return $out;
    }
}
