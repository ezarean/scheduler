<?php
declare(strict_types=1);

/**
 * Google Calendar API v3 over plain HTTPS requests. No SDK, no Composer.
 *
 *  - OAuth 2.0 authorization code flow with PKCE (admin/oauth-google.php)
 *  - Access tokens refresh silently; both tokens are stored encrypted
 *  - Reads events (busy times), writes bookings, creates Google Meet links
 *
 * $account = a calendar_accounts row (method 'google').
 */
final class GoogleCalendarService
{
    /** Only what is needed: read/write events, list calendars, know which account this is. */
    public const SCOPE_EVENTS = 'https://www.googleapis.com/auth/calendar.events';
    public const SCOPE_LIST   = 'https://www.googleapis.com/auth/calendar.calendarlist.readonly';
    private const MAX_PAGES   = 8;      // 8 × 2500 events
    private const TIMEOUT     = 10;

    public static function isConfigured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '';
    }

    public static function clientId(): string
    {
        return trim((string) setting('google_client_id', ''));
    }

    private static function clientSecret(): string
    {
        return decrypt_secret((string) setting('google_client_secret_enc', ''));
    }

    /** Must be registered in Google Cloud exactly like this. */
    public static function redirectUri(): string
    {
        return url('admin/oauth-google.php');
    }

    // ------------------------------------------------------------ OAuth

    public static function authUrl(string $state, string $codeVerifier, string $loginHint = ''): string
    {
        $q = [
            'client_id'             => self::clientId(),
            'redirect_uri'          => self::redirectUri(),
            'response_type'         => 'code',
            'scope'                 => 'openid email ' . self::SCOPE_EVENTS . ' ' . self::SCOPE_LIST,
            'access_type'           => 'offline',   // → refresh token
            'prompt'                => 'consent',   // → refresh token again when reconnecting
            'state'                 => $state,
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        if ($loginHint !== '') {
            $q['login_hint'] = $loginHint;
        }
        return self::endpoint('auth') . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Trade the one-time code for tokens.
     * @return array{access_token:string, refresh_token:string, expires_in:int, email:string}
     */
    public static function exchangeCode(string $code, string $codeVerifier): array
    {
        $t = self::tokenRequest([
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => self::redirectUri(),
            'code_verifier' => $codeVerifier,
        ]);
        $granted = explode(' ', (string) ($t['scope'] ?? ''));
        if (!in_array(self::SCOPE_EVENTS, $granted, true) || !in_array(self::SCOPE_LIST, $granted, true)) {
            throw new RuntimeException('Google Calendar access was not granted. Click "Connect with Google" again and tick both calendar boxes.');
        }
        // The id_token came straight from Google over TLS, so its payload can be read as is.
        $payload = json_decode((string) base64_decode(strtr(explode('.', (string) ($t['id_token'] ?? ''))[1] ?? '', '-_', '+/')), true);
        $email   = is_array($payload) ? strtolower((string) ($payload['email'] ?? '')) : '';
        if ($email === '' || empty($t['access_token'])) {
            throw new RuntimeException('Google did not return the account details. Please try again.');
        }
        return ['access_token' => (string) $t['access_token'], 'refresh_token' => (string) ($t['refresh_token'] ?? ''), 'expires_in' => (int) ($t['expires_in'] ?? 3600), 'email' => $email];
    }

    public static function callbackError(string $error, string $description): string
    {
        return $error === 'access_denied' ? 'Google was not connected: access was declined.' : 'Google was not connected. Please try again.';
    }

    /** Best effort: tell Google to forget our access. */
    public static function revoke(array $account): void
    {
        $token = decrypt_secret($account['refresh_token_enc']) ?: decrypt_secret($account['access_token_enc']);
        if ($token !== '') {
            try {
                HttpClient::raw('POST', self::endpoint('revoke'), http_build_query(['token' => $token]), ['Content-Type: application/x-www-form-urlencoded'], 6);
            } catch (Throwable $e) {
                log_message('sync', 'Google revoke failed: ' . $e->getMessage());
            }
        }
    }

    /** A valid access token, refreshed when it has under 2 minutes left. */
    private static function accessToken(array &$account, bool $force = false): string
    {
        $token = decrypt_secret($account['access_token_enc']);
        if (!$force && $token !== '' && $account['token_expires_at'] !== null && strtotime($account['token_expires_at'] . ' UTC') > time() + 120) {
            return $token;
        }
        $refresh = decrypt_secret($account['refresh_token_enc']);
        if ($refresh === '') {
            throw new CalendarAuthException('Google access has expired. Click Reconnect.');
        }
        $t = self::tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
        $save = [
            'access_token_enc' => encrypt_secret((string) $t['access_token']),
            'token_expires_at' => gmdate('Y-m-d H:i:s', time() + (int) ($t['expires_in'] ?? 3600)),
        ];
        if (!empty($t['refresh_token'])) {
            $save['refresh_token_enc'] = encrypt_secret((string) $t['refresh_token']);
        }
        Database::update('calendar_accounts', $save, 'id = :id', ['id' => (int) $account['id']]);
        $account = array_merge($account, $save);
        return (string) $t['access_token'];
    }

    private static function tokenRequest(array $params): array
    {
        if (!self::isConfigured()) {
            throw new RuntimeException('Google sign-in is not set up yet (Settings → Google Calendar).');
        }
        $params += ['client_id' => self::clientId(), 'client_secret' => self::clientSecret()];
        $res  = HttpClient::raw('POST', self::endpoint('token'), http_build_query($params), ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], self::TIMEOUT);
        $data = json_decode($res['body'], true);
        if ($res['status'] === 200 && is_array($data) && !empty($data['access_token'])) {
            return $data;
        }
        $err = is_array($data) ? (string) ($data['error'] ?? '') : '';
        if ($err === 'invalid_grant' && $params['grant_type'] === 'refresh_token') {
            throw new CalendarAuthException('Google access has expired or was removed. Click Reconnect. If this happens every 7 days, set your Google app to "In production" (Settings → Google Calendar, step 3).');
        }
        throw new RuntimeException(match ($err) {
            'invalid_client'        => 'Google rejected the Client ID or Client Secret. Check them in Settings → Google Calendar.',
            'redirect_uri_mismatch' => 'The redirect address does not match. Add ' . self::redirectUri() . ' to your OAuth client in Google Cloud.',
            'invalid_grant'         => 'The Google sign-in took too long or was already used. Please try again.',
            default                 => 'Google sign-in failed (' . ($err !== '' ? clean_line($err, 60) : 'HTTP ' . $res['status']) . ').',
        });
    }

    // -------------------------------------------------------------- API

    /**
     * @return array{status:int, data:array}
     * @param int[] $allow non-2xx statuses the caller handles itself
     */
    private static function call(array &$account, string $method, string $path, array $query = [], ?array $body = null, array $allow = [], int $timeout = self::TIMEOUT): array
    {
        $url = self::endpoint('api') . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        for ($try = 0; ; $try++) {
            $headers = ['Authorization: Bearer ' . self::accessToken($account, $try > 0), 'Accept: application/json'];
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
            throw new CalendarAuthException('Google no longer accepts this connection. Click Reconnect.');
        }
        $reason = (string) ($data['error']['errors'][0]['reason'] ?? $data['error']['status'] ?? '');
        throw new RuntimeException(match (true) {
            in_array($reason, ['accessNotConfigured', 'SERVICE_DISABLED'], true) => 'The Google Calendar API is not enabled in your Google Cloud project (Settings → Google Calendar, step 1).',
            in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'], true) || $res['status'] === 429 => 'Google asked us to slow down. It will be tried again automatically.',
            $res['status'] === 403 => 'Google refused access to this calendar (no permission).',
            $res['status'] === 404 => 'This Google calendar was not found. It may have been deleted or unshared.',
            default => 'Google Calendar answered with an error (HTTP ' . $res['status'] . ').',
        });
    }

    /** @return array<array{ref:string, name:string, color:string, writable:bool, own:bool, primary:bool}> */
    public static function listCalendars(array &$account): array
    {
        $out = [];
        $page = null;
        for ($i = 0; $i < 4; $i++) {
            $res = self::call($account, 'GET', '/users/me/calendarList', array_filter(['maxResults' => 250, 'pageToken' => $page]));
            foreach ((array) ($res['data']['items'] ?? []) as $c) {
                $role  = (string) ($c['accessRole'] ?? '');
                $out[] = [
                    'ref'      => (string) $c['id'],
                    'name'     => (string) (($c['summaryOverride'] ?? '') ?: ($c['summary'] ?? 'Calendar')),
                    'color'    => (string) ($c['backgroundColor'] ?? '#4285F4'),
                    'writable' => in_array($role, ['owner', 'writer'], true),
                    'own'      => $role === 'owner',
                    'primary'  => !empty($c['primary']),
                ];
            }
            if (!($page = $res['data']['nextPageToken'] ?? null)) {
                break;
            }
        }
        usort($out, static fn ($a, $b) => [$b['primary'], $b['own'], $a['name']] <=> [$a['primary'], $a['own'], $b['name']]);
        return $out;
    }

    public static function test(array &$account): void
    {
        self::call($account, 'GET', '/users/me/calendarList', ['maxResults' => 1]);
    }

    /** Events in [$from, $to) in the shape IcsParser returns. Repeating events arrive expanded. */
    public static function fetchEvents(array &$account, string $calendarId, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeZone $tz, int $timeout = 20): array
    {
        $utc = new DateTimeZone('UTC');
        $out = [];
        $page = null;
        for ($i = 0; $i < self::MAX_PAGES; $i++) {
            $res = self::call($account, 'GET', '/calendars/' . rawurlencode($calendarId) . '/events', array_filter([
                'singleEvents' => 'true',
                'orderBy'      => 'startTime',
                'timeMin'      => $from->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
                'timeMax'      => $to->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
                'maxResults'   => 2500,
                'pageToken'    => $page,
                'fields'       => 'nextPageToken,items(id,status,summary,location,start,end,transparency,eventType,attendees(self,responseStatus))',
            ]), null, [], $timeout);
            foreach ((array) ($res['data']['items'] ?? []) as $e) {
                if (($e['status'] ?? '') === 'cancelled' || in_array($e['eventType'] ?? '', ['workingLocation', 'birthday'], true)) {
                    continue;
                }
                $allDay = isset($e['start']['date']);
                try {
                    $s = $allDay ? new DateTimeImmutable($e['start']['date'] . ' 00:00:00', $tz) : new DateTimeImmutable((string) ($e['start']['dateTime'] ?? ''));
                    $x = $allDay ? new DateTimeImmutable($e['end']['date'] . ' 00:00:00', $tz) : new DateTimeImmutable((string) ($e['end']['dateTime'] ?? ''));
                } catch (Throwable) {
                    continue;
                }
                $declined = (bool) array_filter((array) ($e['attendees'] ?? []), static fn ($a) => !empty($a['self']) && ($a['responseStatus'] ?? '') === 'declined');
                $out[] = [
                    'uid'      => mb_substr((string) $e['id'], 0, 255),
                    'summary'  => mb_substr((string) ($e['summary'] ?? ''), 0, 255),
                    'location' => mb_substr((string) ($e['location'] ?? ''), 0, 255),
                    'start'    => $s->setTimezone($utc),
                    'end'      => $x->setTimezone($utc),
                    'all_day'  => $allDay,
                    'busy'     => ($e['transparency'] ?? 'opaque') !== 'transparent' && !$declined,
                ];
            }
            if (!($page = $res['data']['nextPageToken'] ?? null)) {
                break;
            }
        }
        return $out;
    }

    /**
     * Create or update the event for a booking. The event ID is the booking's
     * calendar UID, so a retry after a timeout can never create a duplicate.
     *
     * @return array{id:string, meet:?string}
     */
    public static function upsertEvent(array &$account, string $calendarId, array $booking, ?string $remoteId, bool $wantMeet): array
    {
        $id   = (string) $booking['ics_uid'];
        $ev   = booking_ics_event($booking, 'host', ['with_people' => false]);
        $tz   = user_tz(['timezone' => $booking['host_timezone'] ?? null])->getName();
        $iso  = static fn (string $utc): array => ['dateTime' => str_replace(' ', 'T', $utc) . 'Z', 'timeZone' => $tz];
        $body = [
            'status'             => 'confirmed',
            'summary'            => $ev['summary'],
            'description'        => $ev['description'],
            'location'           => (string) $ev['location'],
            'start'              => $iso($booking['start_utc']),
            'end'                => $iso($booking['end_utc']),
            'extendedProperties' => ['private' => ['schedulerBooking' => $id]],
        ];
        // No attendees on purpose: the client already gets our own invite, and adding
        // them here would put the meeting on a Google user's calendar twice.
        if ($wantMeet) {
            $body['conferenceData'] = ['createRequest' => ['requestId' => bin2hex(random_bytes(12)), 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']]];
        }
        $base  = '/calendars/' . rawurlencode($calendarId) . '/events';
        $query = ['sendUpdates' => 'none', 'conferenceDataVersion' => 1];

        $res = null;
        if ($remoteId !== null) {
            $res = self::call($account, 'PATCH', $base . '/' . $id, $query, $body, [404, 410]);
        }
        if ($res === null || $res['status'] >= 400) {
            $res = self::call($account, 'POST', $base, $query, ['id' => $id] + $body, [409]);
            if ($res['status'] === 409) {   // created earlier, or deleted by hand: update / revive it
                $res = self::call($account, 'PATCH', $base . '/' . $id, $query, $body);
            }
        }

        $meet = self::meetLink($res['data']);
        // Google may need a moment to create the conference.
        for ($i = 0; $wantMeet && $meet === null && $i < 3 && ($res['data']['conferenceData']['createRequest']['status']['statusCode'] ?? '') === 'pending'; $i++) {
            usleep(700000);
            $res  = self::call($account, 'GET', $base . '/' . $id);
            $meet = self::meetLink($res['data']);
        }
        return ['id' => $id, 'meet' => $meet];
    }

    public static function deleteEvent(array &$account, string $calendarId, string $eventId): void
    {
        self::call($account, 'DELETE', '/calendars/' . rawurlencode($calendarId) . '/events/' . rawurlencode($eventId), ['sendUpdates' => 'none'], null, [404, 410]);
    }

    private static function meetLink(array $event): ?string
    {
        $url = (string) ($event['hangoutLink'] ?? '');
        foreach ((array) ($event['conferenceData']['entryPoints'] ?? []) as $p) {
            if ($url === '' && ($p['entryPointType'] ?? '') === 'video') {
                $url = (string) ($p['uri'] ?? '');
            }
        }
        return preg_match('#^https://meet\.google\.com/[A-Za-z0-9/_-]{3,100}$#', $url) ? $url : null;
    }

    /** Google's endpoints; replaceable only in local development (tests). */
    private static function endpoint(string $which): string
    {
        $dev = config('dev_allow_private_urls', false) ? (string) config('dev_google_base', '') : '';
        if ($dev !== '') {
            return rtrim($dev, '/') . '/' . $which;
        }
        return [
            'auth'   => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token'  => 'https://oauth2.googleapis.com/token',
            'revoke' => 'https://oauth2.googleapis.com/revoke',
            'api'    => 'https://www.googleapis.com/calendar/v3',
        ][$which];
    }
}
