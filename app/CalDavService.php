<?php
declare(strict_types=1);

/**
 * Apple iCloud Calendar over CalDAV (RFC 4791), plain HTTPS + XML.
 *
 *  - Signs in with the Apple ID email and an app-specific password
 *    (both stored encrypted, never the normal Apple password)
 *  - The password is only ever sent to https://*.icloud.com
 *  - PROPFIND finds the calendars, REPORT reads busy times,
 *    PUT / DELETE write bookings as real events
 *
 * $account = a calendar_accounts row (method 'caldav').
 */
final class CalDavService
{
    private const BASE    = 'https://caldav.icloud.com/';
    private const TIMEOUT = 12;
    private const NS = ['d' => 'DAV:', 'c' => 'urn:ietf:params:xml:ns:caldav', 'a' => 'http://apple.com/ns/ical/'];

    /** Accepts "abcd-efgh-ijkl-mnop" (or without dashes). Refuses anything else, such as a normal password. */
    public static function normalizeAppPassword(string $password): string
    {
        $letters = strtolower((string) preg_replace('/[\s-]+/', '', $password));
        if (!preg_match('/^[a-z]{16}$/', $letters)) {
            throw new InvalidArgumentException('That is not an app-specific password (16 letters, like abcd-efgh-ijkl-mnop). Please don\'t use your normal Apple password here.');
        }
        return implode('-', str_split($letters, 4));
    }

    public static function secret(string $email, string $password): string
    {
        return encrypt_secret((string) json_encode(['u' => $email, 'p' => $password]));
    }

    /** Sign in and find the address that holds this account's calendars. */
    public static function discover(array $account): string
    {
        $base = self::base();
        $doc  = self::xml(self::call($account, 'PROPFIND', $base,
            '<d:propfind xmlns:d="DAV:"><d:prop><d:current-user-principal/></d:prop></d:propfind>', 0));
        $principal = self::text($doc, '//d:current-user-principal/d:href');
        if ($principal === '') {
            throw new RuntimeException('Apple did not return the account details. Please try again.');
        }
        $principal = self::absolute($base, $principal);
        $doc  = self::xml(self::call($account, 'PROPFIND', $principal,
            '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-home-set/></d:prop></d:propfind>', 0));
        $home = self::text($doc, '//c:calendar-home-set/d:href');
        if ($home === '') {
            throw new RuntimeException('No iCloud calendars were found. Is Calendar turned on in this account\'s iCloud settings?');
        }
        return self::absolute($principal, $home);
    }

    public static function test(array $account): void
    {
        self::discover($account);
    }

    /** @return array<array{ref:string, name:string, color:string, writable:bool, own:bool, primary:bool}> */
    public static function listCalendars(array $account): array
    {
        $home = (string) $account['home_url'];
        $doc  = self::xml(self::call($account, 'PROPFIND', $home,
            '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:a="http://apple.com/ns/ical/"><d:prop>'
            . '<d:resourcetype/><d:displayname/><d:current-user-privilege-set/><c:supported-calendar-component-set/><a:calendar-color/></d:prop></d:propfind>', 1));
        $out = [];
        $xp  = self::xpath($doc);
        foreach ($xp->query('//d:response') as $r) {
            $isCalendar = $xp->query('.//d:resourcetype/c:calendar', $r)->length > 0;
            $comps = $xp->query('.//c:supported-calendar-component-set/c:comp', $r);
            $events = $comps->length === 0;
            foreach ($comps as $c) {
                $events = $events || strtoupper($c->getAttribute('name')) === 'VEVENT';
            }
            if (!$isCalendar || !$events) {
                continue;   // inbox, outbox, reminders lists
            }
            $privs = $xp->query('.//d:current-user-privilege-set', $r);
            $write = $privs->length === 0 || $xp->query('.//d:current-user-privilege-set/d:privilege/*[self::d:write or self::d:write-content or self::d:bind or self::d:all]', $r)->length > 0;
            $color = trim((string) $xp->evaluate('string(.//a:calendar-color)', $r));
            $out[] = [
                'ref'      => rtrim(self::absolute($home, trim((string) $xp->evaluate('string(./d:href)', $r))), '/') . '/',
                'name'     => trim((string) $xp->evaluate('string(.//d:displayname)', $r)) ?: 'Calendar',
                'color'    => preg_match('/^#[0-9A-Fa-f]{6}/', $color) ? substr($color, 0, 7) : '#111827',
                'writable' => $write,
                'own'      => $write,
                'primary'  => false,
            ];
        }
        return $out;
    }

    /** Events in [$from, $to), repeating ones expanded by IcsParser. */
    public static function fetchEvents(array $account, string $calendarUrl, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeZone $tz, int $timeout = 25): array
    {
        $utc   = new DateTimeZone('UTC');
        $range = 'start="' . $from->setTimezone($utc)->format('Ymd\THis\Z') . '" end="' . $to->setTimezone($utc)->format('Ymd\THis\Z') . '"';
        $doc   = self::xml(self::call($account, 'REPORT', $calendarUrl,
            '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:getetag/><c:calendar-data/></d:prop>'
            . '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:time-range ' . $range . '/></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>', 1, [], $timeout));
        [$ics, $missing] = self::calendarData($doc);

        // Some servers list the events first and want a second request for their content.
        foreach (array_chunk($missing, 50) as $chunk) {
            $hrefs = implode('', array_map(static fn ($h) => '<d:href>' . htmlspecialchars($h, ENT_XML1) . '</d:href>', $chunk));
            $doc   = self::xml(self::call($account, 'REPORT', $calendarUrl,
                '<c:calendar-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><c:calendar-data/></d:prop>' . $hrefs . '</c:calendar-multiget>', 1, [], $timeout));
            $ics = array_merge($ics, self::calendarData($doc)[0]);
        }

        $out = [];
        foreach ($ics as $one) {
            array_push($out, ...(new IcsParser($tz))->parse($one, $from, $to));
            if (count($out) > 10000) {
                break;
            }
        }
        return $out;
    }

    /** Create or replace the event for a booking. Returns its address. */
    public static function putEvent(array $account, string $calendarUrl, array $booking, ?string $href): string
    {
        $href = $href ?: rtrim($calendarUrl, '/') . '/' . $booking['ics_uid'] . '.ics';
        // No METHOD and no attendees: CalDAV forbids the first, and iCloud would email the second.
        $ics  = ics_calendar([booking_ics_event($booking, 'host', ['with_people' => false])], null);
        self::call($account, 'PUT', $href, $ics, null, ['Content-Type: text/calendar; charset=utf-8']);
        return $href;
    }

    public static function deleteEvent(array $account, string $href): void
    {
        self::call($account, 'DELETE', $href, null, null, [], self::TIMEOUT, [404, 410]);
    }

    // -----------------------------------------------------------------

    /** Request with Basic auth. Follows redirects only within iCloud, keeping the method and body. */
    private static function call(array $account, string $method, string $url, ?string $body, ?int $depth, array $headers = [], int $timeout = self::TIMEOUT, array $allow = []): string
    {
        $cred = json_decode(decrypt_secret($account['secret_enc']), true);
        if (!is_array($cred) || empty($cred['u']) || empty($cred['p'])) {
            throw new CalendarAuthException('The saved Apple sign-in could not be read. Click Reconnect.');
        }
        $headers[] = 'Authorization: Basic ' . base64_encode($cred['u'] . ':' . $cred['p']);
        if ($depth !== null) {
            $headers[] = 'Depth: ' . $depth;
            $headers[] = 'Content-Type: application/xml; charset=utf-8';
            $body = '<?xml version="1.0" encoding="utf-8"?>' . $body;
        }
        for ($hop = 0; $hop < 4; $hop++) {
            self::assertAppleHost($url);
            $res = HttpClient::raw($method, $url, $body, $headers, $timeout, 15 * 1024 * 1024);
            if (in_array($res['status'], [301, 302, 307, 308], true) && !empty($res['headers']['location'])) {
                $url = self::absolute($url, $res['headers']['location']);
                continue;
            }
            break;
        }
        $s = $res['status'];
        if (($s >= 200 && $s < 300) || in_array($s, $allow, true)) {
            return $res['body'];
        }
        if ($s === 401) {
            throw new CalendarAuthException('Apple rejected the sign-in. Check the Apple ID email, or create a new app-specific password and click Reconnect.');
        }
        throw new RuntimeException(match (true) {
            $s === 403 => 'iCloud refused this action (is the calendar read-only?).',
            $s === 404 => 'This iCloud calendar was not found. It may have been deleted.',
            $s === 412 || $s === 409 => 'iCloud reports a conflict: this event already exists in another of your calendars.',
            $s === 429 || $s === 503 => 'iCloud is busy. It will be tried again automatically.',
            default => 'iCloud answered with an error (HTTP ' . $s . ').',
        });
    }

    /** The Apple password must never leave Apple's servers. */
    private static function assertAppleHost(string $url): void
    {
        if (self::base() !== self::BASE && str_starts_with($url, (string) preg_replace('#^(https?://[^/]+/).*#', '$1', self::base()))) {
            return;   // local test server
        }
        $p = parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));
        if (($p['scheme'] ?? '') !== 'https' || !($host === 'icloud.com' || str_ends_with($host, '.icloud.com'))) {
            throw new RuntimeException('Unexpected address from iCloud; the request was stopped for safety.');
        }
    }

    private static function base(): string
    {
        $dev = config('dev_allow_private_urls', false) ? (string) config('dev_caldav_base', '') : '';
        return $dev !== '' ? $dev : self::BASE;
    }

    private static function xml(string $body): DOMDocument
    {
        if (!class_exists('DOMDocument')) {
            throw new RuntimeException('PHP\'s "dom" / "xml" extension is needed for iCloud. Enable it in cPanel → Select PHP Version → Extensions.');
        }
        $doc = new DOMDocument();
        // No DTDs (entity tricks), no network access while parsing.
        if (trim($body) === '' || stripos($body, '<!DOCTYPE') !== false || !@$doc->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_PARSEHUGE)) {
            throw new RuntimeException('iCloud sent an answer that could not be read. Please try again.');
        }
        return $doc;
    }

    private static function xpath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        foreach (self::NS as $prefix => $uri) {
            $xp->registerNamespace($prefix, $uri);
        }
        return $xp;
    }

    private static function text(DOMDocument $doc, string $query): string
    {
        return trim((string) self::xpath($doc)->evaluate('string(' . $query . ')'));
    }

    /** @return array{0: string[], 1: string[]} [ics bodies, hrefs without a body] */
    private static function calendarData(DOMDocument $doc): array
    {
        $xp = self::xpath($doc);
        $ics = $missing = [];
        foreach ($xp->query('//d:response') as $r) {
            $data = trim((string) $xp->evaluate('string(.//c:calendar-data)', $r));
            $href = trim((string) $xp->evaluate('string(./d:href)', $r));
            if ($data !== '') {
                $ics[] = $data;
            } elseif (str_ends_with(strtolower($href), '.ics')) {
                $missing[] = $href;
            }
        }
        return [$ics, $missing];
    }

    private static function absolute(string $base, string $href): string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $p = parse_url($base);
        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . '/' . ltrim($href, '/');
    }
}
