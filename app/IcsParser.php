<?php
declare(strict_types=1);

/**
 * Zero-dependency iCalendar (RFC 5545) reader for external busy-time feeds.
 *
 * Supports: folded lines, quoted parameters, VEVENT, TZID (IANA names,
 * Windows/Outlook names, VTIMEZONE offsets as fallback), UTC "Z" times,
 * floating times, all-day (VALUE=DATE) events, DTEND or DURATION,
 * STATUS:CANCELLED, TRANSP / X-MICROSOFT-CDO-BUSYSTATUS (free vs busy),
 * RRULE (DAILY / WEEKLY / MONTHLY / YEARLY with INTERVAL, COUNT, UNTIL,
 * BYDAY incl. ordinals like 2TU / -1FR, BYMONTHDAY, BYMONTH, WKST),
 * EXDATE, RDATE and RECURRENCE-ID overrides.
 *
 *   $p = new IcsParser(new DateTimeZone('America/Los_Angeles'));
 *   $events = $p->parse($ics, $windowStart, $windowEnd);
 *   // [['uid','summary','location','start'(UTC),'end'(UTC),'all_day','busy'], ...]
 */
final class IcsParser
{
    public const MAX_EVENTS = 5000;
    private const MAX_ITERATIONS = 20000;
    private const DAYS = ['SU' => 0, 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6];

    /** Windows time zone names used by Outlook/Exchange → IANA. */
    private const WINDOWS_ZONES = [
        'Dateline Standard Time' => 'Etc/GMT+12', 'UTC-11' => 'Etc/GMT+11', 'Hawaiian Standard Time' => 'Pacific/Honolulu',
        'Alaskan Standard Time' => 'America/Anchorage', 'Pacific Standard Time' => 'America/Los_Angeles',
        'Pacific Standard Time (Mexico)' => 'America/Tijuana', 'US Mountain Standard Time' => 'America/Phoenix',
        'Mountain Standard Time' => 'America/Denver', 'Mountain Standard Time (Mexico)' => 'America/Mazatlan',
        'Central Standard Time' => 'America/Chicago', 'Central Standard Time (Mexico)' => 'America/Mexico_City',
        'Canada Central Standard Time' => 'America/Regina', 'Central America Standard Time' => 'America/Guatemala',
        'Eastern Standard Time' => 'America/New_York', 'US Eastern Standard Time' => 'America/Indiana/Indianapolis',
        'SA Pacific Standard Time' => 'America/Bogota', 'Atlantic Standard Time' => 'America/Halifax',
        'Venezuela Standard Time' => 'America/Caracas', 'SA Western Standard Time' => 'America/La_Paz',
        'Pacific SA Standard Time' => 'America/Santiago', 'Newfoundland Standard Time' => 'America/St_Johns',
        'E. South America Standard Time' => 'America/Sao_Paulo', 'Argentina Standard Time' => 'America/Buenos_Aires',
        'SA Eastern Standard Time' => 'America/Cayenne', 'Greenland Standard Time' => 'America/Godthab',
        'Montevideo Standard Time' => 'America/Montevideo', 'UTC-02' => 'Etc/GMT+2', 'Azores Standard Time' => 'Atlantic/Azores',
        'Cape Verde Standard Time' => 'Atlantic/Cape_Verde', 'UTC' => 'UTC', 'Coordinated Universal Time' => 'UTC',
        'GMT Standard Time' => 'Europe/London', 'Greenwich Standard Time' => 'Atlantic/Reykjavik', 'Morocco Standard Time' => 'Africa/Casablanca',
        'W. Europe Standard Time' => 'Europe/Berlin', 'Central Europe Standard Time' => 'Europe/Budapest',
        'Romance Standard Time' => 'Europe/Paris', 'Central European Standard Time' => 'Europe/Warsaw',
        'W. Central Africa Standard Time' => 'Africa/Lagos', 'GTB Standard Time' => 'Europe/Bucharest',
        'E. Europe Standard Time' => 'Europe/Chisinau', 'FLE Standard Time' => 'Europe/Kiev', 'Israel Standard Time' => 'Asia/Jerusalem',
        'Egypt Standard Time' => 'Africa/Cairo', 'South Africa Standard Time' => 'Africa/Johannesburg', 'Turkey Standard Time' => 'Europe/Istanbul',
        'Arabic Standard Time' => 'Asia/Baghdad', 'Arab Standard Time' => 'Asia/Riyadh', 'Russian Standard Time' => 'Europe/Moscow',
        'E. Africa Standard Time' => 'Africa/Nairobi', 'Iran Standard Time' => 'Asia/Tehran', 'Arabian Standard Time' => 'Asia/Dubai',
        'Azerbaijan Standard Time' => 'Asia/Baku', 'Afghanistan Standard Time' => 'Asia/Kabul', 'Pakistan Standard Time' => 'Asia/Karachi',
        'West Asia Standard Time' => 'Asia/Tashkent', 'India Standard Time' => 'Asia/Kolkata', 'Sri Lanka Standard Time' => 'Asia/Colombo',
        'Nepal Standard Time' => 'Asia/Kathmandu', 'Central Asia Standard Time' => 'Asia/Almaty', 'Bangladesh Standard Time' => 'Asia/Dhaka',
        'Myanmar Standard Time' => 'Asia/Yangon', 'SE Asia Standard Time' => 'Asia/Bangkok', 'China Standard Time' => 'Asia/Shanghai',
        'Singapore Standard Time' => 'Asia/Singapore', 'Malay Peninsula Standard Time' => 'Asia/Singapore', 'Taipei Standard Time' => 'Asia/Taipei',
        'W. Australia Standard Time' => 'Australia/Perth', 'Tokyo Standard Time' => 'Asia/Tokyo', 'Korea Standard Time' => 'Asia/Seoul',
        'Cen. Australia Standard Time' => 'Australia/Adelaide', 'AUS Central Standard Time' => 'Australia/Darwin',
        'E. Australia Standard Time' => 'Australia/Brisbane', 'AUS Eastern Standard Time' => 'Australia/Sydney',
        'Tasmania Standard Time' => 'Australia/Hobart', 'West Pacific Standard Time' => 'Pacific/Port_Moresby',
        'New Zealand Standard Time' => 'Pacific/Auckland', 'Fiji Standard Time' => 'Pacific/Fiji', 'Tonga Standard Time' => 'Pacific/Tongatapu',
    ];

    private ?string $calendarName = null;
    private ?DateTimeZone $calendarTz = null;
    /** TZID → fixed offset fallback from VTIMEZONE blocks. */
    private array $vtimezones = [];
    private array $warnings = [];
    /** Work left for repeating events in one file, so a hostile feed cannot keep the server busy. */
    private int $budget = 400000;

    public function __construct(private DateTimeZone $defaultTz)
    {
    }

    public function calendarName(): ?string
    {
        return $this->calendarName;
    }

    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Parse an .ics document and return event instances overlapping the window.
     * @return array<array{uid:string,summary:string,location:string,start:DateTimeImmutable,end:DateTimeImmutable,all_day:bool,busy:bool}>
     */
    public function parse(string $ics, DateTimeInterface $windowStart, DateTimeInterface $windowEnd): array
    {
        $ws = $windowStart->getTimestamp();
        $we = $windowEnd->getTimestamp();

        $components = $this->tokenize($ics);
        $masters    = [];
        $overrides  = [];

        foreach ($components as $vevent) {
            if (isset($vevent['RECURRENCE-ID'])) {
                $overrides[] = $vevent;
            } else {
                $masters[] = $vevent;
            }
        }

        // Index overrides by UID + original start timestamp.
        $overrideIndex = [];
        foreach ($overrides as $o) {
            $uid = (string) ($o['UID'][0]['value'] ?? '');
            $rid = $this->parseDateProp($o['RECURRENCE-ID'][0]);
            if ($rid !== null) {
                $overrideIndex[$uid][$rid['dt']->getTimestamp()] = $o;
            }
        }

        $out = [];
        foreach ($masters as $ev) {
            foreach ($this->expand($ev, $ws, $we, $overrideIndex) as $inst) {
                $out[] = $inst;
                if (count($out) >= self::MAX_EVENTS) {
                    $this->warnings[] = 'Event limit reached; later events were skipped.';
                    break 2;
                }
            }
        }

        // Overrides whose master is missing (some feeds export them alone).
        $masterUids = array_flip(array_map(fn ($m) => (string) ($m['UID'][0]['value'] ?? ''), $masters));
        foreach ($overrides as $o) {
            if (!isset($masterUids[(string) ($o['UID'][0]['value'] ?? '')]) && ($inst = $this->single($o)) && $this->overlaps($inst, $ws, $we)) {
                $out[] = $inst;
            }
        }

        usort($out, static fn ($a, $b) => $a['start'] <=> $b['start']);
        return $out;
    }

    // =================================================================
    // Lexing
    // =================================================================

    /** Unfold, split into lines, and return a list of VEVENT property maps. */
    private function tokenize(string $ics): array
    {
        $ics = preg_replace('/^\xEF\xBB\xBF/', '', $ics) ?? $ics;
        $ics = str_replace(["\r\n", "\r"], "\n", $ics);
        $ics = preg_replace("/\n[ \t]/", '', $ics) ?? $ics;   // RFC 5545 §3.1 unfolding

        $events = [];
        $stack  = [];
        $current = null;
        $tzid = null;
        $tzOffsets = [];

        foreach (explode("\n", $ics) as $line) {
            if ($line === '') {
                continue;
            }
            $prop = $this->parseLine($line);
            if ($prop === null) {
                continue;
            }
            [$name, $params, $value] = $prop;

            if ($name === 'BEGIN') {
                $stack[] = strtoupper($value);
                if (strtoupper($value) === 'VEVENT' && count($stack) === 2) {
                    $current = [];
                } elseif (strtoupper($value) === 'VTIMEZONE') {
                    $tzid = null;
                    $tzOffsets = [];
                }
                continue;
            }
            if ($name === 'END') {
                $closed = array_pop($stack);
                if ($closed === 'VEVENT' && $current !== null && count($stack) === 1) {
                    $events[] = $current;
                    $current = null;
                } elseif ($closed === 'VTIMEZONE' && $tzid !== null) {
                    $this->vtimezones[$tzid] = $tzOffsets['STANDARD'] ?? ($tzOffsets['DAYLIGHT'] ?? null);
                }
                continue;
            }

            $top = end($stack);
            if ($top === 'VCALENDAR') {
                if ($name === 'X-WR-CALNAME') {
                    $this->calendarName = mb_substr($this->unescape($value), 0, 100);
                } elseif ($name === 'X-WR-TIMEZONE' && ($tz = $this->ianaOrWindows($value))) {
                    $this->calendarTz = $tz;
                }
            } elseif ($top === 'VTIMEZONE' && $name === 'TZID') {
                $tzid = $this->cleanTzid($value);
            } elseif (($top === 'STANDARD' || $top === 'DAYLIGHT') && $name === 'TZOFFSETTO') {
                $tzOffsets[$top] = $value;
            } elseif ($top === 'VEVENT' && $current !== null && count($stack) === 2) {
                $current[$name][] = ['params' => $params, 'value' => $value];
            }
        }
        return $events;
    }

    /** "NAME;P1=a;P2=\"b:c\":value" → [NAME, [P1 => a, P2 => b:c], value] */
    private function parseLine(string $line): ?array
    {
        $len = strlen($line);
        $inQuote = false;
        $colon = -1;
        for ($i = 0; $i < $len; $i++) {
            $c = $line[$i];
            if ($c === '"') {
                $inQuote = !$inQuote;
            } elseif ($c === ':' && !$inQuote) {
                $colon = $i;
                break;
            }
        }
        if ($colon < 1) {
            return null;
        }
        $head  = substr($line, 0, $colon);
        $value = substr($line, $colon + 1);

        $parts = [];
        $buf = '';
        $inQuote = false;
        for ($i = 0, $n = strlen($head); $i < $n; $i++) {
            $c = $head[$i];
            if ($c === '"') {
                $inQuote = !$inQuote;
                $buf .= $c;
            } elseif ($c === ';' && !$inQuote) {
                $parts[] = $buf;
                $buf = '';
            } else {
                $buf .= $c;
            }
        }
        $parts[] = $buf;

        $name = strtoupper(trim((string) array_shift($parts)));
        $params = [];
        foreach ($parts as $p) {
            if (str_contains($p, '=')) {
                [$k, $v] = explode('=', $p, 2);
                $params[strtoupper(trim($k))] = trim($v, '"');
            }
        }
        return [$name, $params, $value];
    }

    private function unescape(string $v): string
    {
        return strtr($v, ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
    }

    // =================================================================
    // Dates & time zones
    // =================================================================

    private function cleanTzid(string $tzid): string
    {
        return trim(ltrim(trim($tzid, '"'), '/'));
    }

    private function ianaOrWindows(string $tzid): ?DateTimeZone
    {
        $tzid = $this->cleanTzid($tzid);
        if ($tzid === '') {
            return null;
        }
        if (preg_match('#^tzone://Microsoft/(Utc|UTC)$#', $tzid)) {
            return new DateTimeZone('UTC');
        }
        static $iana = null;
        $iana ??= array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC));
        if (isset($iana[$tzid])) {
            return new DateTimeZone($tzid);
        }
        // "/mozilla.org/20070129_1/Europe/Berlin", "(UTC+01:00) Amsterdam, Berlin" etc.
        if (preg_match('#([A-Za-z]+/[A-Za-z_]+(?:/[A-Za-z_]+)?)$#', $tzid, $m) && isset($iana[$m[1]])) {
            return new DateTimeZone($m[1]);
        }
        if (isset(self::WINDOWS_ZONES[$tzid])) {
            return new DateTimeZone(self::WINDOWS_ZONES[$tzid]);
        }
        foreach (self::WINDOWS_ZONES as $win => $zone) {
            if (strcasecmp($win, $tzid) === 0) {
                return new DateTimeZone($zone);
            }
        }
        return null;
    }

    /** Resolve a TZID parameter (or floating time) to a zone. */
    private function zoneFor(?string $tzid): DateTimeZone
    {
        if ($tzid !== null && $tzid !== '') {
            if ($z = $this->ianaOrWindows($tzid)) {
                return $z;
            }
            $off = $this->vtimezones[$this->cleanTzid($tzid)] ?? null;
            if ($off && preg_match('/^([+-])(\d{2})(\d{2})/', $off, $m)) {
                $this->warnings[] = "Unknown time zone \"{$tzid}\": using fixed offset {$m[1]}{$m[2]}:{$m[3]}.";
                return new DateTimeZone($m[1] . $m[2] . ':' . $m[3]);
            }
            $this->warnings[] = "Unknown time zone \"{$tzid}\": using the calendar default.";
        }
        return $this->calendarTz ?? $this->defaultTz;
    }

    /**
     * Parse a DATE or DATE-TIME property.
     * @return array{dt: DateTimeImmutable, all_day: bool, tz: DateTimeZone}|null  dt is in its own zone
     */
    private function parseDateProp(array $prop): ?array
    {
        $v = trim((string) $prop['value']);
        $params = $prop['params'];
        // Value lists (EXDATE/RDATE) are handled by the caller; take the first here.
        if (str_contains($v, ',')) {
            $v = explode(',', $v)[0];
        }
        if (($params['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $v)) {
            if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m)) {
                return null;
            }
            $tz = $this->defaultTz; // all-day dates are the calendar owner's local days
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', "{$m[1]}-{$m[2]}-{$m[3]}", $tz);
            return $dt ? ['dt' => $dt, 'all_day' => true, 'tz' => $tz] : null;
        }
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})?(Z)?$/i', $v, $m)) {
            return null;
        }
        $tz = !empty($m[7]) ? new DateTimeZone('UTC') : $this->zoneFor($params['TZID'] ?? null);
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] !== '' ? $m[6] : '00'), $tz);
        return $dt ? ['dt' => $dt, 'all_day' => false, 'tz' => $tz] : null;
    }

    /** ISO 8601 duration (P1D, PT1H30M, -PT15M, P1W) → seconds. */
    private function durationSeconds(string $v): ?int
    {
        if (!preg_match('/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', trim($v), $m)) {
            return null;
        }
        $s = ((int) ($m[2] ?? 0)) * 604800 + ((int) ($m[3] ?? 0)) * 86400 + ((int) ($m[4] ?? 0)) * 3600 + ((int) ($m[5] ?? 0)) * 60 + ((int) ($m[6] ?? 0));
        return ($m[1] ?? '') === '-' ? -$s : $s;
    }

    // =================================================================
    // Events & recurrence
    // =================================================================

    /** Base fields of one VEVENT (no recurrence). */
    private function single(array $ev): ?array
    {
        if (strtoupper((string) ($ev['STATUS'][0]['value'] ?? '')) === 'CANCELLED' || !isset($ev['DTSTART'])) {
            return null;
        }
        $start = $this->parseDateProp($ev['DTSTART'][0]);
        if ($start === null) {
            return null;
        }
        $end = isset($ev['DTEND']) ? $this->parseDateProp($ev['DTEND'][0]) : null;
        if ($end !== null) {
            $len = $end['dt']->getTimestamp() - $start['dt']->getTimestamp();
        } elseif (isset($ev['DURATION']) && ($d = $this->durationSeconds((string) $ev['DURATION'][0]['value'])) !== null) {
            $len = $d;
        } else {
            $len = $start['all_day'] ? 86400 : 0;
        }
        $len = max(0, min($len, 400 * 86400));

        $transp = strtoupper((string) ($ev['TRANSP'][0]['value'] ?? 'OPAQUE'));
        $msBusy = strtoupper((string) ($ev['X-MICROSOFT-CDO-BUSYSTATUS'][0]['value'] ?? ''));
        $busy   = $transp !== 'TRANSPARENT' && $msBusy !== 'FREE';

        return [
            'uid'      => mb_substr((string) ($ev['UID'][0]['value'] ?? md5(serialize($ev['DTSTART']))), 0, 255),
            'summary'  => mb_substr($this->unescape((string) ($ev['SUMMARY'][0]['value'] ?? '')), 0, 255),
            'location' => mb_substr($this->unescape((string) ($ev['LOCATION'][0]['value'] ?? '')), 0, 255),
            'start'    => $start['dt']->setTimezone(new DateTimeZone('UTC')),
            'end'      => $start['dt']->setTimezone(new DateTimeZone('UTC'))->modify('+' . $len . ' seconds'),
            'all_day'  => $start['all_day'],
            'busy'     => $busy,
            '_local'   => $start['dt'],
            '_len'     => $len,
        ];
    }

    private function overlaps(array $inst, int $ws, int $we): bool
    {
        $s = $inst['start']->getTimestamp();
        $e = max($inst['end']->getTimestamp(), $s + 1);
        return $s < $we && $e > $ws;
    }

    private function clean(array $inst): array
    {
        unset($inst['_local'], $inst['_len']);
        return $inst;
    }

    /** All instances of a master event that overlap the window. */
    private function expand(array $ev, int $ws, int $we, array $overrideIndex): array
    {
        $base = $this->single($ev);
        if ($base === null) {
            return [];
        }
        $uid = $base['uid'];
        $ovr = $overrideIndex[$uid] ?? [];

        if (!isset($ev['RRULE']) && !isset($ev['RDATE'])) {
            return $this->overlaps($base, $ws, $we) ? [$this->clean($base)] : [];
        }

        // EXDATEs (may repeat, may hold comma lists, may be DATE-only).
        $exTs = [];
        $exDates = [];
        foreach ($ev['EXDATE'] ?? [] as $prop) {
            foreach (explode(',', (string) $prop['value']) as $v) {
                $p = $this->parseDateProp(['params' => $prop['params'], 'value' => $v]);
                if ($p) {
                    if ($p['all_day']) {
                        $exDates[$p['dt']->format('Ymd')] = true;
                    } else {
                        $exTs[$p['dt']->getTimestamp()] = true;
                    }
                }
            }
        }

        $local   = $base['_local'];
        $starts  = isset($ev['RRULE']) ? $this->rrule((string) $ev['RRULE'][0]['value'], $local, $base['all_day'], $ws - $base['_len'], $we) : [$local];
        foreach ($ev['RDATE'] ?? [] as $prop) {
            foreach (explode(',', (string) $prop['value']) as $v) {
                if ($p = $this->parseDateProp(['params' => $prop['params'], 'value' => $v])) {
                    $starts[] = $p['dt'];
                }
            }
        }

        $out = [];
        $seen = [];
        foreach ($starts as $s) {
            $ts = $s->getTimestamp();
            if (isset($seen[$ts]) || isset($exTs[$ts]) || isset($exDates[$s->format('Ymd')])) {
                continue;
            }
            $seen[$ts] = true;
            if (isset($ovr[$ts])) {
                $o = $this->single($ovr[$ts]);    // moved / edited / cancelled single instance
                if ($o && $this->overlaps($o, $ws, $we)) {
                    $out[] = $this->clean($o);
                }
                continue;
            }
            $inst = $base;
            $inst['start'] = $s->setTimezone(new DateTimeZone('UTC'));
            $inst['end']   = $inst['start']->modify('+' . $base['_len'] . ' seconds');
            if ($this->overlaps($inst, $ws, $we)) {
                $out[] = $this->clean($inst);
            }
        }
        return $out;
    }

    /**
     * Expand an RRULE in local wall-clock time (so DST is handled correctly).
     * Returns local DateTimeImmutable starts from DTSTART up to $we.
     */
    private function rrule(string $rule, DateTimeImmutable $dtstart, bool $allDay, int $ws, int $we): array
    {
        $r = [];
        foreach (explode(';', strtoupper($rule)) as $part) {
            if (str_contains($part, '=')) {
                [$k, $v] = explode('=', $part, 2);
                $r[$k] = $v;
            }
        }
        $freq     = $r['FREQ'] ?? '';
        $interval = max(1, (int) ($r['INTERVAL'] ?? 1));
        $count    = isset($r['COUNT']) ? max(1, (int) $r['COUNT']) : null;
        $until    = null;
        if (isset($r['UNTIL'])) {
            $u = $this->parseDateProp(['params' => [], 'value' => $r['UNTIL']]);
            if ($u) {
                // A DATE-only UNTIL includes that whole day.
                $until = $u['all_day'] ? $u['dt']->setTimezone($dtstart->getTimezone())->setTime(23, 59, 59)->getTimestamp() : $u['dt']->getTimestamp();
            }
        }
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            $this->warnings[] = "Unsupported repeat rule FREQ={$freq}; only the first occurrence is used.";
            return [$dtstart];
        }

        $byDay = [];
        foreach (array_filter(explode(',', $r['BYDAY'] ?? '')) as $d) {
            if (preg_match('/^([+-]?\d{1,2})?(SU|MO|TU|WE|TH|FR|SA)$/', $d, $m)) {
                $byDay[] = [($m[1] ?? '') === '' ? 0 : (int) $m[1], self::DAYS[$m[2]]];
            }
        }
        $byMonthDay = array_map('intval', array_filter(explode(',', $r['BYMONTHDAY'] ?? ''), 'strlen'));
        $byMonth    = array_map('intval', array_filter(explode(',', $r['BYMONTH'] ?? ''), 'strlen'));
        $wkst       = self::DAYS[$r['WKST'] ?? 'MO'] ?? 1;

        $time = [(int) $dtstart->format('H'), (int) $dtstart->format('i'), (int) $dtstart->format('s')];
        $at = static fn (DateTimeImmutable $d) => $d->setTime($time[0], $time[1], $time[2]);

        $out = [];
        $n = 0;
        $startTs = $dtstart->getTimestamp();
        $period = $dtstart->setTime(0, 0);

        // Fast-forward far past occurrences when no COUNT has to be honoured.
        if ($count === null && $freq !== 'YEARLY') {
            $skipTo = $ws - 35 * 86400; // jump to just before the window (with margin)
            $unit = $freq === 'DAILY' ? 86400 * $interval : ($freq === 'WEEKLY' ? 604800 * $interval : 0);
            if ($unit > 0 && $startTs < $skipTo) {
                $periods = intdiv($skipTo - $startTs, $unit);
                $period = $period->modify('+' . ($periods * ($freq === 'DAILY' ? $interval : 7 * $interval)) . ' days');
            } elseif ($freq === 'MONTHLY' && $startTs < $skipTo) {
                $months = intdiv(intdiv($skipTo - $startTs, 86400 * 31), $interval) * $interval;
                $period = $period->modify('first day of this month')->modify("+{$months} months");
            }
        }
        if ($freq === 'WEEKLY') {
            $diff = ((int) $period->format('w') - $wkst + 7) % 7;
            $period = $period->modify("-{$diff} days");
        } elseif ($freq === 'MONTHLY') {
            $period = $period->modify('first day of this month');
        } elseif ($freq === 'YEARLY') {
            $period = $period->setDate((int) $period->format('Y'), 1, 1);
        }

        for ($iter = 0; $iter < self::MAX_ITERATIONS && $this->budget-- > 0; $iter++) {
            if ($period->getTimestamp() > $we + 86400) {
                return $out;   // past the window: done
            }
            $candidates = match ($freq) {
                'DAILY'   => [$period],
                'WEEKLY'  => $this->weeklyDays($period, $byDay, $dtstart),
                'MONTHLY' => $this->monthlyDays($period, $byDay, $byMonthDay, $dtstart),
                'YEARLY'  => $this->yearlyDays($period, $byMonth, $byMonthDay, $byDay, $dtstart),
            };
            sort($candidates);
            foreach ($candidates as $day) {
                if ($freq === 'DAILY' && (($byDay && !in_array((int) $day->format('w'), array_column($byDay, 1), true))
                    || ($byMonth && !in_array((int) $day->format('n'), $byMonth, true))
                    || ($byMonthDay && !in_array((int) $day->format('j'), $byMonthDay, true)))) {
                    continue;
                }
                $occ = $allDay ? $day : $at($day);
                $ts = $occ->getTimestamp();
                if ($ts < $startTs) {
                    continue;
                }
                if (($until !== null && $ts > $until) || ($count !== null && $n >= $count)) {
                    return $out;
                }
                $n++;
                if ($ts > $we) {
                    return $out;
                }
                $out[] = $occ;
            }
            $period = match ($freq) {
                'DAILY'   => $period->modify("+{$interval} days"),
                'WEEKLY'  => $period->modify('+' . (7 * $interval) . ' days'),
                'MONTHLY' => $period->modify("+{$interval} months"),
                'YEARLY'  => $period->modify("+{$interval} years"),
            };
        }
        $this->warnings[] = 'A repeating event was cut off (too many occurrences).';
        return $out;
    }

    private function weeklyDays(DateTimeImmutable $weekStart, array $byDay, DateTimeImmutable $dtstart): array
    {
        $days = $byDay ? array_unique(array_column($byDay, 1)) : [(int) $dtstart->format('w')];
        $base = (int) $weekStart->format('w');
        $out = [];
        foreach ($days as $dow) {
            $out[] = $weekStart->modify('+' . (($dow - $base + 7) % 7) . ' days');
        }
        return $out;
    }

    private function monthlyDays(DateTimeImmutable $monthStart, array $byDay, array $byMonthDay, DateTimeImmutable $dtstart): array
    {
        $dim = (int) $monthStart->format('t');
        $out = [];
        if ($byMonthDay) {
            foreach ($byMonthDay as $d) {
                $day = $d < 0 ? $dim + $d + 1 : $d;
                if ($day >= 1 && $day <= $dim) {
                    $out[] = $monthStart->modify('+' . ($day - 1) . ' days');
                }
            }
            if ($byDay) {   // BYMONTHDAY + BYDAY = intersection (e.g. "Friday the 13th")
                $wd = array_column($byDay, 1);
                $out = array_values(array_filter($out, static fn ($d) => in_array((int) $d->format('w'), $wd, true)));
            }
            return $out;
        }
        if ($byDay) {
            foreach ($byDay as [$ord, $dow]) {
                $matches = [];
                for ($i = 0; $i < $dim; $i++) {
                    $d = $monthStart->modify("+{$i} days");
                    if ((int) $d->format('w') === $dow) {
                        $matches[] = $d;
                    }
                }
                if ($ord === 0) {
                    array_push($out, ...$matches);
                } elseif ($ord > 0 && isset($matches[$ord - 1])) {
                    $out[] = $matches[$ord - 1];
                } elseif ($ord < 0 && isset($matches[count($matches) + $ord])) {
                    $out[] = $matches[count($matches) + $ord];
                }
            }
            return $out;
        }
        $day = (int) $dtstart->format('j');   // months without that day are skipped (RFC 5545)
        return $day <= $dim ? [$monthStart->modify('+' . ($day - 1) . ' days')] : [];
    }

    private function yearlyDays(DateTimeImmutable $yearStart, array $byMonth, array $byMonthDay, array $byDay, DateTimeImmutable $dtstart): array
    {
        $months = $byMonth ?: [(int) $dtstart->format('n')];
        $out = [];
        foreach ($months as $m) {
            $monthStart = $yearStart->setDate((int) $yearStart->format('Y'), $m, 1);
            if ($byMonthDay || $byDay) {
                array_push($out, ...$this->monthlyDays($monthStart, $byDay, $byMonthDay, $dtstart));
            } else {
                $day = (int) $dtstart->format('j');
                if ($day <= (int) $monthStart->format('t')) {   // Feb 29 only in leap years
                    $out[] = $monthStart->modify('+' . ($day - 1) . ' days');
                }
            }
        }
        return $out;
    }
}
