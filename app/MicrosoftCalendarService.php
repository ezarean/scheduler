<?php
declare(strict_types=1);

/**
 * Microsoft 365 / Outlook.com calendars through Microsoft Graph v1.0,
 * plain HTTPS requests. No Graph SDK, no Composer.
 *
 *  - OAuth 2.0 authorization code flow with PKCE (admin/oauth-microsoft.php)
 *  - Tokens refresh silently and rotate; both are stored encrypted
 *  - Reads busy times (calendarView), writes bookings, creates Teams links
 *
 * Only Calendars.ReadWrite is requested. Teams links come from the event itself
 * (isOnlineMeeting), so OnlineMeetings.ReadWrite is not needed, and personal
 * Microsoft accounts could not grant it.
 *
 * $account = a calendar_accounts row (method 'microsoft').
 */
final class MicrosoftCalendarService
{
    private const SCOPES    = 'openid email profile offline_access https://graph.microsoft.com/Calendars.ReadWrite';
    private const MAX_PAGES = 12;       // 12 × 500 events
    private const TIMEOUT   = 10;
    /** Our tag on every event we create: finds it again even if an answer got lost. */
    private const TAG       = 'String {6b1f7c2e-4b0a-4f0e-9a53-2d6f1c0b7e11} Name SchedulerBooking';

    public static function isConfigured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '';
    }

    public static function clientId(): string
    {
        return trim((string) setting('ms_client_id', ''));
    }

    private static function clientSecret(): string
    {
        return decrypt_secret((string) setting('ms_client_secret_enc', ''));
    }

    /** common (work + personal), organizations, consumers, or one organization's ID / domain. */
    public static function tenant(): string
    {
        $t = strtolower(trim((string) setting('ms_tenant_id', '')));
        return self::validTenant($t) ? $t : 'common';
    }

    public static function validTenant(string $t): bool
    {
        return (bool) preg_match('/^(common|organizations|consumers|[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}|[a-z0-9-]+(\.[a-z0-9-]+)+)$/i', $t);
    }

    /** Must be registered in Microsoft Entra exactly like this (platform "Web"). */
    public static function redirectUri(): string
    {
        return url('admin/oauth-microsoft.php');
    }

    // ------------------------------------------------------------ OAuth

    public static function authUrl(string $state, string $codeVerifier, string $loginHint = ''): string
    {
        $q = [
            'client_id'             => self::clientId(),
            'response_type'         => 'code',
            'response_mode'         => 'query',
            'redirect_uri'          => self::redirectUri(),
            'scope'                 => self::SCOPES,
            'state'                 => $state,
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        $q += $loginHint !== '' ? ['login_hint' => $loginHint] : ['prompt' => 'select_account'];
        return self::endpoint('authorize') . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{access_token:string, refresh_token:string, expires_in:int, email:string} */
    public static function exchangeCode(string $code, string $codeVerifier): array
    {
        $t = self::tokenRequest([
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => self::redirectUri(),
            'code_verifier' => $codeVerifier,
            'scope'         => self::SCOPES,
        ]);
        if (!preg_match('#(^|[\s/])Calendars\.ReadWrite(\s|$)#i', (string) ($t['scope'] ?? ''))) {
            throw new RuntimeException('Microsoft did not grant calendar access. Click "Connect with Microsoft" again and accept the calendar permission.');
        }
        // The id_token came straight from Microsoft over TLS, so its payload can be read as is.
        $p     = json_decode((string) base64_decode(strtr(explode('.', (string) ($t['id_token'] ?? ''))[1] ?? '', '-_', '+/')), true);
        $email = is_array($p) ? strtolower((string) (($p['email'] ?? '') ?: ($p['preferred_username'] ?? ''))) : '';
        if ($email === '' || empty($t['access_token'])) {
            throw new RuntimeException('Microsoft did not return the account details. Please try again.');
        }
        return ['access_token' => (string) $t['access_token'], 'refresh_token' => (string) ($t['refresh_token'] ?? ''), 'expires_in' => (int) ($t['expires_in'] ?? 3600), 'email' => $email];
    }

    /** What to tell the user when Microsoft sends them back with an error. */
    public static function callbackError(string $error, string $description): string
    {
        if (preg_match('/AADSTS(90094|90093|65001|650052|65004)/', $description) || $error === 'consent_required') {
            return str_contains($description, 'AADSTS65004')
                ? 'Microsoft was not connected: access was declined.'
                : 'Your organization only allows apps an administrator has approved. Ask your Microsoft 365 admin to approve this app (link in Settings → Microsoft 365).';
        }
        return $error === 'access_denied' ? 'Microsoft was not connected: access was declined.' : 'Microsoft was not connected. Please try again.';
    }

    /** Microsoft has no per-app revoke call; deleting our tokens ends our access. */
    public static function revoke(array $account): void
    {
    }

    private static function accessToken(array &$account, bool $force = false): string
    {
        $token = decrypt_secret($account['access_token_enc']);
        if (!$force && $token !== '' && $account['token_expires_at'] !== null && strtotime($account['token_expires_at'] . ' UTC') > time() + 120) {
            return $token;
        }
        $refresh = decrypt_secret($account['refresh_token_enc']);
        if ($refresh === '') {
            throw new CalendarAuthException('Microsoft access has expired. Click Reconnect.');
        }
        $t = self::tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'scope' => self::SCOPES]);
        $save = [
            'access_token_enc' => encrypt_secret((string) $t['access_token']),
            'token_expires_at' => gmdate('Y-m-d H:i:s', time() + (int) ($t['expires_in'] ?? 3600)),
        ];
        if (!empty($t['refresh_token'])) {   // Microsoft rotates it: always keep the newest
            $save['refresh_token_enc'] = encrypt_secret((string) $t['refresh_token']);
        }
        Database::update('calendar_accounts', $save, 'id = :id', ['id' => (int) $account['id']]);
        $account = array_merge($account, $save);
        return (string) $t['access_token'];
    }

    private static function tokenRequest(array $params): array
    {
        if (!self::isConfigured()) {
            throw new RuntimeException('Microsoft sign-in is not set up yet (Settings → Microsoft 365).');
        }
        $params += ['client_id' => self::clientId(), 'client_secret' => self::clientSecret()];
        $res  = HttpClient::raw('POST', self::endpoint('token'), http_build_query($params), ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], self::TIMEOUT);
        $data = json_decode($res['body'], true);
        if ($res['status'] === 200 && is_array($data) && !empty($data['access_token'])) {
            return $data;
        }
        $err  = is_array($data) ? (string) ($data['error'] ?? '') : '';
        $desc = is_array($data) ? (string) ($data['error_description'] ?? '') : '';
        if (in_array($err, ['invalid_grant', 'interaction_required', 'consent_required', 'login_required'], true) && $params['grant_type'] === 'refresh_token') {
            throw new CalendarAuthException('Microsoft access has expired or was removed. Click Reconnect.');
        }
        throw new RuntimeException(match (true) {
            str_contains($desc, 'AADSTS7000222') => 'The Microsoft Client Secret has expired. Create a new one in Microsoft Entra and save it in Settings → Microsoft 365.',
            $err === 'invalid_client'            => 'Microsoft rejected the Client Secret. Copy the secret\'s Value (not its ID) into Settings → Microsoft 365.',
            $err === 'unauthorized_client'       => 'Microsoft does not know this Client ID for this kind of account. Check the Client ID, the tenant and the supported account types.',
            str_contains($desc, 'AADSTS50011')   => 'The redirect address does not match. Add ' . self::redirectUri() . ' to your app in Microsoft Entra (platform: Web).',
            $err === 'invalid_grant'             => 'The Microsoft sign-in took too long or was already used. Please try again.',
            default                              => 'Microsoft sign-in failed (' . ($err !== '' ? clean_line($err, 60) : 'HTTP ' . $res['status']) . ').',
        });
    }

    // ------------------------------------------------------------ Graph

    /**
     * @param int[] $allow non-2xx statuses the caller handles itself
     * @return array{status:int, data:array}
     */
    private static function call(array &$account, string $method, string $pathOrUrl, array $query = [], ?array $body = null, array $allow = [], int $timeout = self::TIMEOUT): array
    {
        $api = self::endpoint('api');
        $url = str_starts_with($pathOrUrl, '/') ? $api . $pathOrUrl : $pathOrUrl;
        if (!str_starts_with($url, $api . '/')) {   // a "next page" link must stay on Graph: it gets our token
            throw new RuntimeException('Unexpected address from Microsoft; the request was stopped for safety.');
        }
        $url .= $query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
        for ($try = 0; ; $try++) {
            $headers = [
                'Authorization: Bearer ' . self::accessToken($account, $try > 0),
                'Accept: application/json',
                'Prefer: IdType="ImmutableId"',   // IDs survive when you move an event to another calendar
            ];
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            $res = HttpClient::raw($method, $url, $body === null ? null : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $headers, $timeout, 15 * 1024 * 1024);
            if ($res['status'] === 401 && $try === 0) {
                continue;   // token revoked early: refresh once
            }
            break;
        }
        $data = json_decode($res['body'], true);
        $data = is_array($data) ? $data : [];
        if (($res['status'] >= 200 && $res['status'] < 300) || in_array($res['status'], $allow, true)) {
            return ['status' => $res['status'], 'data' => $data];
        }
        if ($res['status'] === 401) {
            throw new CalendarAuthException('Microsoft no longer accepts this connection. Click Reconnect.');
        }
        $code = (string) ($data['error']['code'] ?? '');
        throw new RuntimeException(match (true) {
            str_starts_with($code, 'MailboxNotEnabled') || $code === 'MailboxNotSupportedForRESTAPI' => 'This Microsoft account has no Outlook mailbox, so it has no calendar to connect.',
            $res['status'] === 429 || $res['status'] === 503 || $res['status'] === 504 => 'Microsoft is busy or asked us to slow down. It will be tried again automatically.',
            $res['status'] === 403 => 'Microsoft refused access to this calendar (no permission).',
            $res['status'] === 404 => 'This Outlook calendar was not found. It may have been deleted or unshared.',
            default => 'Microsoft answered with an error (HTTP ' . $res['status'] . ($code !== '' ? ', ' . clean_line($code, 60) : '') . ').',
        });
    }

    /** @return array<array{ref:string, name:string, color:string, writable:bool, own:bool, primary:bool, meetings:bool}> */
    public static function listCalendars(array &$account): array
    {
        $me   = strtolower(CalendarAccounts::email($account));
        $out  = [];
        $next = '/me/calendars';
        $query = ['$top' => 100, '$select' => 'id,name,hexColor,canEdit,isDefaultCalendar,owner,allowedOnlineMeetingProviders'];
        for ($i = 0; $i < 4 && $next; $i++) {
            $res   = self::call($account, 'GET', $next, $query);
            $query = [];
            foreach ((array) ($res['data']['value'] ?? []) as $c) {
                $owner = strtolower((string) ($c['owner']['address'] ?? ''));
                $hex   = '#' . ltrim((string) ($c['hexColor'] ?? ''), '#');
                $out[] = [
                    'ref'      => (string) $c['id'],
                    'name'     => (string) ($c['name'] ?? 'Calendar'),
                    'color'    => preg_match('/^#[0-9A-Fa-f]{6}$/', $hex) ? $hex : '#0A64AD',
                    'writable' => !empty($c['canEdit']),
                    // Holiday calendars are read-only; shared ones belong to someone else.
                    'own'      => !empty($c['isDefaultCalendar']) || (!empty($c['canEdit']) && ($owner === '' || $owner === $me)),
                    'primary'  => !empty($c['isDefaultCalendar']),
                    'meetings' => in_array('teamsForBusiness', (array) ($c['allowedOnlineMeetingProviders'] ?? []), true),
                ];
            }
            $next = $res['data']['@odata.nextLink'] ?? null;
        }
        usort($out, static fn ($a, $b) => [$b['primary'], $b['own'], $a['name']] <=> [$a['primary'], $a['own'], $b['name']]);
        return $out;
    }

    public static function test(array &$account): void
    {
        self::call($account, 'GET', '/me/calendars', ['$top' => 1, '$select' => 'id']);
    }

    /** Events in [$from, $to) in the shape IcsParser returns. Repeating events arrive expanded. */
    public static function fetchEvents(array &$account, string $calendarId, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeZone $tz, int $timeout = 20): array
    {
        $utc = new DateTimeZone('UTC');
        // Outlook IDs say nothing about our bookings, so translate the ones we wrote.
        $ours = array_column(Database::fetchAll('SELECT remote_id, ics_uid FROM booking_sync WHERE account_id = ? AND remote_id IS NOT NULL', [(int) $account['id']]), 'ics_uid', 'remote_id');
        $out  = [];
        $next = '/me/calendars/' . rawurlencode($calendarId) . '/calendarView';
        $query = [
            'startDateTime' => $from->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'endDateTime'   => $to->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            '$top'          => 500,
            '$orderby'      => 'start/dateTime',
            '$select'       => 'id,subject,location,start,end,isAllDay,isCancelled,showAs,responseStatus,transactionId',
        ];
        for ($i = 0; $i < self::MAX_PAGES && $next; $i++) {
            $res   = self::call($account, 'GET', $next, $query, null, [], $timeout);
            $query = [];
            foreach ((array) ($res['data']['value'] ?? []) as $e) {
                $s = self::time($e['start'] ?? null);
                $x = self::time($e['end'] ?? null);
                if (!empty($e['isCancelled']) || $s === null || $x === null) {
                    continue;
                }
                $allDay = !empty($e['isAllDay']);
                if ($allDay) {
                    $s = self::dayStart($s, $tz);
                    $x = self::dayStart($x, $tz);
                }
                $id  = (string) $e['id'];
                $tag = (string) ($e['transactionId'] ?? '');
                $out[] = [
                    'uid'      => $ours[$id] ?? (preg_match('/^[a-f0-9]{32}$/', $tag) ? $tag : mb_substr($id, 0, 255)),
                    'summary'  => mb_substr((string) ($e['subject'] ?? ''), 0, 255),
                    'location' => mb_substr((string) ($e['location']['displayName'] ?? ''), 0, 255),
                    'start'    => $s->setTimezone($utc),
                    'end'      => $x->setTimezone($utc),
                    'all_day'  => $allDay,
                    'busy'     => !in_array($e['showAs'] ?? 'busy', ['free', 'workingElsewhere'], true) && ($e['responseStatus']['response'] ?? '') !== 'declined',
                ];
            }
            $next = $res['data']['@odata.nextLink'] ?? null;
        }
        return $out;
    }

    /**
     * Create or update the event for a booking.
     * @return array{id:string, meet:?string}
     */
    public static function upsertEvent(array &$account, string $calendarId, array $booking, ?string $remoteId, bool $wantMeet, bool $again = false): array
    {
        $uid  = (string) $booking['ics_uid'];
        $ev   = booking_ics_event($booking, 'host', ['with_people' => false]);
        $time = static fn (string $utc): array => ['dateTime' => str_replace(' ', 'T', $utc), 'timeZone' => 'UTC'];
        $core = [
            'subject' => $ev['summary'],
            'start'   => $time($booking['start_utc']),
            'end'     => $time($booking['end_utc']),
            'showAs'  => 'busy',
        ];
        if ($wantMeet) {
            $core += ['isOnlineMeeting' => true, 'onlineMeetingProvider' => 'teamsForBusiness'];
        }
        // Outlook keeps the Teams details inside the text and the location of the event.
        // Overwriting either would switch the meeting off, so they are only set once.
        $hasTeams = $wantMeet || is_teams_url((string) ($booking['meet_url'] ?? ''));
        $text = ['body' => ['contentType' => 'text', 'content' => $ev['description']]];
        $place = ['location' => ['displayName' => (string) $ev['location']]];

        $events = '/me/calendars/' . rawurlencode($calendarId) . '/events';
        $res = null;
        if ($remoteId === null) {
            // No attendees on purpose: the client already gets our own invite.
            $new = $core + $text + ($hasTeams ? [] : $place) + [
                'transactionId'                 => $uid,   // a repeated request cannot create a second event
                'singleValueExtendedProperties' => [['id' => self::TAG, 'value' => $uid]],
            ];
            if ($again) {   // Outlook remembers the transactionId of the deleted event
                unset($new['transactionId']);
            }
            $res = self::call($account, 'POST', $events, [], $new, $again ? [] : [409]);
            if ($res['status'] === 409) {
                $remoteId = self::findByTag($account, $events, $uid);
                if ($remoteId === null) {   // that earlier event was deleted by hand
                    unset($new['transactionId']);
                    $res = self::call($account, 'POST', $events, [], $new);
                }
            }
        }
        if ($remoteId !== null) {
            $res = self::call($account, 'PATCH', '/me/events/' . rawurlencode($remoteId), [], $core + ($hasTeams ? [] : $text + $place), [404, 410]);
            if ($res['status'] >= 400) {        // deleted in Outlook: create it again
                if ($again) {
                    throw new RuntimeException('Outlook could not find the event it just listed. It will be tried again automatically.');
                }
                return self::recreate($account, $calendarId, $booking, $remoteId, $wantMeet);
            }
        }

        $id   = (string) ($res['data']['id'] ?? $remoteId);
        $meet = self::teamsLink($res['data']);
        for ($i = 0; $wantMeet && $meet === null && $i < 3; $i++) {   // Teams may need a moment
            usleep(700000);
            $res  = self::call($account, 'GET', '/me/events/' . rawurlencode($id), ['$select' => 'id,onlineMeeting']);
            $meet = self::teamsLink($res['data']);
        }
        return ['id' => $id, 'meet' => $meet];
    }

    /** The event was deleted in Outlook but the booking is still on. Its Teams room is gone too. */
    private static function recreate(array &$account, string $calendarId, array $booking, string $goneId, bool $wantMeet): array
    {
        $found = self::findByTag($account, '/me/calendars/' . rawurlencode($calendarId) . '/events', (string) $booking['ics_uid']);
        if ($found !== null && $found !== $goneId) {   // an earlier try made it, but its answer got lost
            return self::upsertEvent($account, $calendarId, $booking, $found, $wantMeet, true);
        }
        $hadTeams = is_teams_url((string) ($booking['meet_url'] ?? ''));
        if ($hadTeams) {
            $booking['meet_url'] = null;
            $booking['location'] = '';
        }
        return self::upsertEvent($account, $calendarId, $booking, null, $wantMeet || $hadTeams, true);
    }

    private static function findByTag(array &$account, string $events, string $uid): ?string
    {
        $res = self::call($account, 'GET', $events, [
            '$select' => 'id', '$top' => 1,
            '$filter' => "singleValueExtendedProperties/Any(ep: ep/id eq '" . self::TAG . "' and ep/value eq '{$uid}')",
        ]);
        $id = $res['data']['value'][0]['id'] ?? null;
        return is_string($id) && $id !== '' ? $id : null;
    }

    public static function deleteEvent(array &$account, string $calendarId, string $eventId): void
    {
        self::call($account, 'DELETE', '/me/events/' . rawurlencode($eventId), [], null, [404, 410]);
    }

    private static function teamsLink(array $event): ?string
    {
        $url = (string) ($event['onlineMeeting']['joinUrl'] ?? '');
        return is_teams_url($url) && strlen($url) <= 1000 ? $url : null;
    }

    /** Graph sends UTC wall-clock times such as 2027-01-13T18:00:00.0000000. */
    private static function time(mixed $t): ?DateTimeImmutable
    {
        if (!is_array($t) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', (string) ($t['dateTime'] ?? ''), $m)) {
            return null;
        }
        return new DateTimeImmutable($m[0], new DateTimeZone('UTC'));
    }

    /**
     * All-day events mean a date, not a moment. Midnight UTC is that date as written;
     * any other hour is the owner's own midnight expressed in UTC.
     */
    private static function dayStart(DateTimeImmutable $t, DateTimeZone $tz): DateTimeImmutable
    {
        $date = $t->format('H:i') === '00:00' ? $t->format('Y-m-d') : $t->setTimezone($tz)->modify('+6 hours')->format('Y-m-d');
        return new DateTimeImmutable($date . ' 00:00:00', $tz);
    }

    /** Microsoft's endpoints; replaceable only in local development (tests). */
    private static function endpoint(string $which): string
    {
        $dev = config('dev_allow_private_urls', false) ? (string) config('dev_microsoft_base', '') : '';
        if ($dev !== '') {
            return rtrim($dev, '/') . ($which === 'api' ? '/v1.0' : '/' . self::tenant() . '/oauth2/v2.0/' . $which);
        }
        return $which === 'api'
            ? 'https://graph.microsoft.com/v1.0'
            : 'https://login.microsoftonline.com/' . rawurlencode(self::tenant()) . '/oauth2/v2.0/' . $which;
    }
}
