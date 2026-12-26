<?php
declare(strict_types=1);

/**
 * Global helper functions.
 *
 *  1. Config & settings      config(), setting(), setting_set()
 *  2. Output & escaping      e(), json_response(), status_badge()
 *  3. URLs & redirects       url(), asset(), redirect(), safe_next()
 *  4. Flash & old input      flash(), flashes(), flash_html(), old()
 *  5. Request & client       is_post(), is_https(), client_ip(), request_json()
 *  6. Security utilities     random_token(), token_hash(), encrypt_secret(),
 *                            rate_limit(), honeypot_field(), honeypot_passed()
 *  7. Date & timezone        host_tz(), utc_dt(), fmt_date(), fmt_time()
 *  8. Calendar               ics_*(), booking_ics(), google_calendar_url(),
 *                            outlook_calendar_url(), ics_download()
 *  9. Logging                log_message()
 */

// =====================================================================
// 1. CONFIG & SETTINGS
// =====================================================================

/** Read app/config.php values with dot notation: config('db.host'). */
function config(?string $key = null, mixed $default = null): mixed
{
    static $config = null;
    if ($config === null) {
        $file   = APP_DIR . '/config.php';
        $config = is_file($file) ? (array) require $file : [];
    }
    if ($key === null) {
        return $config;
    }

    $value = $config;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

/** In-memory cache for the settings table (one query per request). */
final class SettingsStore
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Database::fetchAll('SELECT setting_key, setting_value FROM settings') as $row) {
                self::$cache[$row['setting_key']] = $row['setting_value'];
            }
        }
        return self::$cache;
    }

    public static function set(string $key, ?string $value): void
    {
        Database::execute(
            'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [$key, $value]
        );
        self::all();
        self::$cache[$key] = $value;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }
}

/** Get a setting value (string) or the default when missing/empty. */
function setting(string $key, ?string $default = null): ?string
{
    $all = SettingsStore::all();
    $val = $all[$key] ?? null;
    return ($val === null || $val === '') ? $default : (string) $val;
}

/** Boolean setting ('1'/'0'). */
function setting_bool(string $key, bool $default = false): bool
{
    $val = setting($key);
    return $val === null ? $default : in_array(strtolower($val), ['1', 'true', 'yes', 'on'], true);
}

/** Integer setting. */
function setting_int(string $key, int $default = 0): int
{
    $val = setting($key);
    return ($val === null || !is_numeric($val)) ? $default : (int) $val;
}

/** Save a setting. */
function setting_set(string $key, string|int|bool|null $value): void
{
    if (is_bool($value)) {
        $value = $value ? '1' : '0';
    }
    SettingsStore::set($key, $value === null ? null : (string) $value);
}

// =====================================================================
// 2. OUTPUT & ESCAPING
// =====================================================================

/** Escape for HTML text and attribute contexts. Use on EVERY dynamic value. */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** Encode a value for safe embedding inside a <script> block. */
function js_value(mixed $value): string
{
    return (string) json_encode(
        $value,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}

/** Send a JSON response and stop. */
function json_response(array $data, int $status = 200): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Stop with an HTTP error page. */
function abort(int $status = 404, string $message = 'Page not found.'): never
{
    if (defined('IS_API') && IS_API) {
        json_response(['ok' => false, 'error' => $message], $status);
    }
    http_response_code($status);
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . $status . '</title>'
       . '<body style="font-family:Inter,system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;background:#f8fafc;color:#0f172a">'
       . '<div style="text-align:center;padding:24px"><p style="font-size:3rem;font-weight:700;margin:0;color:#4f46e5">' . $status . '</p>'
       . '<p style="color:#475569">' . e($message) . '</p>'
       . '<a href="' . e(url()) . '" style="color:#4f46e5;text-decoration:none;font-weight:600">Go home</a></div>';
    exit;
}

/** Tailwind badge for a booking status. */
function status_badge(string $status): string
{
    $map = [
        'confirmed'   => ['Confirmed',   'bg-emerald-50 text-emerald-700 ring-emerald-600/20', 'bg-emerald-500'],
        'pending'     => ['Pending',     'bg-amber-50 text-amber-700 ring-amber-600/20',       'bg-amber-500'],
        'cancelled'   => ['Cancelled',   'bg-rose-50 text-rose-700 ring-rose-600/20',          'bg-rose-500'],
        'rescheduled' => ['Rescheduled', 'bg-slate-100 text-slate-600 ring-slate-500/20',      'bg-slate-400'],
        'active'      => ['Active',      'bg-emerald-50 text-emerald-700 ring-emerald-600/20', 'bg-emerald-500'],
        'inactive'    => ['Inactive',    'bg-slate-100 text-slate-600 ring-slate-500/20',      'bg-slate-400'],
    ];
    [$label, $classes, $dot] = $map[$status] ?? [ucfirst($status), 'bg-slate-100 text-slate-600 ring-slate-500/20', 'bg-slate-400'];

    return '<span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ' . $classes . '">'
         . '<span class="h-1.5 w-1.5 rounded-full ' . $dot . '"></span>' . e($label) . '</span>';
}

// =====================================================================
// 3. URLS & REDIRECTS
// =====================================================================

/** Absolute URL inside the app, always built from config (never Host header). */
function url(string $path = '', array $query = []): string
{
    $base = rtrim((string) config('base_url', ''), '/');
    $url  = $base . '/' . ltrim($path, '/');
    if ($query) {
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    return $url;
}

/** URL to a file in /assets with a cache-busting version. */
function asset(string $path): string
{
    $file = ROOT_DIR . '/assets/' . ltrim($path, '/');
    $v    = is_file($file) ? (string) filemtime($file) : APP_VERSION;
    return url('assets/' . ltrim($path, '/'), ['v' => $v]);
}

/** Public booking link for an event type (clean URL unless 'clean_urls' => false). */
function booking_url(string $slug): string
{
    return config('clean_urls', true) ? url('book/' . rawurlencode($slug)) : url('book.php', ['slug' => $slug]);
}

/** Client's private manage link. */
function manage_url(string $token, array $query = []): string
{
    return config('clean_urls', true)
        ? url('manage/' . $token, $query)
        : url('manage.php', ['token' => $token] + $query);
}

/** Private iCal subscription feed URL. */
function feed_url(string $token): string
{
    return config('clean_urls', true) ? url('feed/' . $token . '.ics') : url('feed.php', ['token' => $token]);
}

/** Redirect to an app path or an internal absolute URL, then stop. */
function redirect(string $pathOrUrl = '', int $status = 302): never
{
    // Absolute or root-relative targets must stay inside the app (no open redirects).
    $target = (preg_match('#^https?://#i', $pathOrUrl) || str_starts_with($pathOrUrl, '/'))
        ? safe_next($pathOrUrl, '')
        : url($pathOrUrl);

    header('Location: ' . $target, true, $status);
    exit;
}

/** True if $url points inside this application (absolute or root-relative). */
function is_internal_url(string $url): bool
{
    if ($url === '' || preg_match('#[\x00-\x20\x7F\\\\]#', $url) || str_starts_with($url, '//')) {
        return false;
    }
    $base = rtrim((string) config('base_url', ''), '/');
    if (preg_match('#^https?://#i', $url)) {
        return $base !== '' && ($url === $base || str_starts_with($url, $base . '/') || str_starts_with($url, $base . '?'));
    }
    $basePath = rtrim((string) (parse_url($base, PHP_URL_PATH) ?? ''), '/');
    return str_starts_with($url, '/') && ($basePath === '' || str_starts_with($url, $basePath . '/'));
}

/**
 * Sanitize a ?next= redirect target (blocks open redirects).
 * Returns an absolute internal URL or the fallback path.
 */
function safe_next(?string $next, string $fallback = 'admin/'): string
{
    $next = (string) $next;
    if ($next !== '' && is_internal_url($next)) {
        if (preg_match('#^https?://#i', $next)) {
            return $next;
        }
        $origin = preg_replace('#^(https?://[^/]+).*$#i', '$1', (string) config('base_url'));
        return $origin . $next;
    }
    return url($fallback);
}

/** Current request URL path (for "active" nav states). */
function current_path(): string
{
    return (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
}

// =====================================================================
// 4. FLASH MESSAGES & OLD INPUT
// =====================================================================

/** Queue a one-time message: flash('success', 'Saved!'). Types: success|error|warning|info */
function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

/** Pull and clear all queued messages. */
function flashes(): array
{
    $messages = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return is_array($messages) ? $messages : [];
}

/** Render queued messages as dismissible Tailwind alerts. */
function flash_html(): string
{
    $styles = [
        'success' => ['border-emerald-200 bg-emerald-50 text-emerald-800', 'M5 13l4 4L19 7'],
        'error'   => ['border-rose-200 bg-rose-50 text-rose-800',          'M6 18L18 6M6 6l12 12'],
        'warning' => ['border-amber-200 bg-amber-50 text-amber-800',       'M12 9v4m0 4h.01'],
        'info'    => ['border-indigo-200 bg-indigo-50 text-indigo-800',    'M13 16h-1v-4h-1m1-4h.01'],
    ];
    $html = '';
    foreach (flashes() as $f) {
        [$cls, $icon] = $styles[$f['type']] ?? $styles['info'];
        $html .= '<div class="flash mb-4 flex items-start gap-3 rounded-xl border px-4 py-3 text-sm shadow-sm transition-opacity duration-300 ' . $cls . '" role="alert">'
               . '<svg class="mt-0.5 h-4 w-4 flex-none" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="' . $icon . '"/></svg>'
               . '<p class="flex-1">' . e($f['message']) . '</p>'
               . '<button type="button" class="opacity-60 hover:opacity-100" onclick="this.parentElement.remove()" aria-label="Dismiss">&times;</button>'
               . '</div>';
    }
    return $html;
}

/** Remember submitted input for one redirect (passwords are never kept). */
function with_old_input(array $input): void
{
    foreach ($input as $k => $v) {
        if (stripos((string) $k, 'password') !== false || $k === Csrf::FIELD) {
            unset($input[$k]);
        }
    }
    $_SESSION['_old'] = $input;
}

/** Previously submitted value (escaped by caller with e()). */
function old(string $key, string $default = ''): string
{
    static $old = null;
    if ($old === null) {
        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);
    }
    $val = $old[$key] ?? $default;
    return is_scalar($val) ? (string) $val : $default;
}

// =====================================================================
// 5. REQUEST & CLIENT
// =====================================================================

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** Allow only the given HTTP method(s); 405 otherwise. */
function require_method(string ...$methods): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
        abort(405, 'Method not allowed.');
    }
}

/** Trimmed string from $_POST (or $_GET with $source = 'get'). */
function input(string $key, string $default = '', string $source = 'post'): string
{
    $bag = $source === 'get' ? $_GET : $_POST;
    $val = $bag[$key] ?? $default;
    return is_string($val) ? trim($val) : $default;
}

/** Was this request made over HTTPS (proxy headers only if trusted)? */
function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    if (config('trust_proxy', false)) {
        if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
            return true;
        }
        if (str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), '"https"')) {
            return true;
        }
    }
    return false;
}

/**
 * Visitor IP. Proxy headers are ignored unless 'trust_proxy' is true in
 * config.php (e.g. behind Cloudflare), so attackers cannot spoof it.
 */
function client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

    if (config('trust_proxy', false)) {
        // Your proxy appends the address it saw at the END of this header.
        // Everything before it was sent by the visitor and can be made up.
        $chain = explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        $last  = trim((string) end($chain));
        if (filter_var($last, FILTER_VALIDATE_IP)) {
            return $last;
        }
    }
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/** Packed binary IP for VARBINARY(16) columns. */
function ip_binary(?string $ip = null): string
{
    $packed = @inet_pton($ip ?? client_ip());
    return $packed === false ? "\0\0\0\0" : $packed;
}

/**
 * Address used for throttling. One IPv6 customer controls a whole /64 network, so
 * the last 64 bits are ignored; otherwise a new address per request avoids any limit.
 */
function ip_bucket(?string $ip = null): string
{
    $bin = ip_binary($ip);
    if (strlen($bin) !== 16) {
        return $bin;
    }
    return str_starts_with($bin, "\0\0\0\0\0\0\0\0\0\0\xFF\xFF") ? substr($bin, 12) : substr($bin, 0, 8) . str_repeat("\0", 8);
}

/** Decode a JSON request body (max 64 KB). Returns [] on failure. */
function request_json(int $maxBytes = 65536): array
{
    $raw = (string) file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === '' || strlen($raw) > $maxBytes) {
        return [];
    }
    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return [];
    }
    return is_array($data) ? $data : [];
}

// =====================================================================
// 6. SECURITY UTILITIES
// =====================================================================

/** URL-safe random token (base64url). 32 bytes → 43 characters. */
function random_token(int $bytes = 32): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

/** SHA-256 hex digest, used for storing high-entropy tokens. */
function token_hash(string $token): string
{
    return hash('sha256', $token);
}

/** Derive a purpose-specific 32-byte key from the app key. */
function app_subkey(string $purpose): string
{
    $master = base64_decode((string) config('app_key', ''), true);
    if ($master === false || strlen($master) < 32) {
        throw new RuntimeException('Missing or invalid app_key in config.php.');
    }
    return hash_hmac('sha256', $purpose, $master, true);
}

/** Encrypt a secret (e.g. SMTP password) for storage. AES-256-GCM. */
function encrypt_secret(string $plain): string
{
    if ($plain === '') {
        return '';
    }
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($plain, 'aes-256-gcm', app_subkey('secret-encryption'), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) {
        throw new RuntimeException('Encryption failed.');
    }
    return 'v1:' . base64_encode($iv . $tag . $ct);
}

/** Decrypt a value from encrypt_secret(). Returns '' if tampered/invalid. */
function decrypt_secret(?string $stored): string
{
    if ($stored === null || !str_starts_with($stored, 'v1:')) {
        return '';
    }
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) {
        return '';
    }
    $plain = openssl_decrypt(
        substr($raw, 28), 'aes-256-gcm', app_subkey('secret-encryption'),
        OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16)
    );
    return $plain === false ? '' : $plain;
}

/**
 * Sliding-window rate limit per visitor. Records a hit and returns true if
 * the request is allowed, false if the limit is exceeded.
 *
 *   if (!rate_limit('booking', 10, 3600)) json_response([...], 429);
 */
function rate_limit(string $bucket, int $maxHits, int $windowSeconds): bool
{
    return throttle_allow($bucket, ip_bucket(), $maxHits, $windowSeconds);
}

/** The same per account, email address...: any key instead of the visitor's IP. */
function throttle(string $bucket, string $key, int $maxHits, int $windowSeconds): bool
{
    return throttle_allow($bucket, throttle_key($key), $maxHits, $windowSeconds);
}

/** Hits recorded with throttle_hit() inside the window (for counting failures only). */
function throttle_count(string $bucket, string $key, int $windowSeconds): int
{
    return (int) Database::value(
        'SELECT COUNT(*) FROM rate_limits WHERE bucket = ? AND ip_address = ? AND hit_at > (UTC_TIMESTAMP() - INTERVAL ? SECOND)',
        [$bucket, throttle_key($key), $windowSeconds]
    );
}

function throttle_hit(string $bucket, string $key): void
{
    Database::execute('INSERT INTO rate_limits (bucket, ip_address, hit_at) VALUES (?, ?, UTC_TIMESTAMP())', [$bucket, throttle_key($key)]);
}

/** 16-byte key for the rate_limits table; the original value is not stored. */
function throttle_key(string $key): string
{
    return substr(hash('sha256', mb_strtolower($key), true), 0, 16);
}

/** Record first, then count: simultaneous requests cannot all pass the check at once. */
function throttle_allow(string $bucket, string $binaryKey, int $maxHits, int $windowSeconds): bool
{
    $id = Database::insert('rate_limits', ['bucket' => $bucket, 'ip_address' => $binaryKey]);
    $hits = (int) Database::value(
        'SELECT COUNT(*) FROM rate_limits WHERE bucket = ? AND ip_address = ? AND id <= ? AND hit_at > (UTC_TIMESTAMP() - INTERVAL ? SECOND)',
        [$bucket, $binaryKey, $id, $windowSeconds]
    );
    if ($hits > $maxHits) {
        Database::execute('DELETE FROM rate_limits WHERE id = ?', [$id]);   // refused requests do not extend the wait
        return false;
    }
    if (random_int(1, 100) === 1) {
        Database::execute('DELETE FROM rate_limits WHERE hit_at < (UTC_TIMESTAMP() - INTERVAL 1 DAY)');
    }
    return true;
}

/** Stop with 429 when this visitor has already tried too many unknown private links. */
function guard_token_guessing(): void
{
    if (throttle_count('bad-token', bin2hex(ip_bucket()), 900) >= 20) {
        header('Retry-After: 900');
        abort(429, 'Too many invalid links from your network. Please try again in 15 minutes.');
    }
}

/** Record an unknown private link (manage, confirmation, feed, cron). */
function note_bad_token(): void
{
    throttle_hit('bad-token', bin2hex(ip_bucket()));
}

/**
 * Honeypot + timing trap for public forms.
 * Renders a field humans never see plus a signed timestamp.
 */
function honeypot_field(): string
{
    $ts  = (string) time();
    $sig = hash_hmac('sha256', $ts, app_subkey('honeypot'));
    return '<div aria-hidden="true" style="position:absolute!important;left:-10000px!important;top:auto;width:1px;height:1px;overflow:hidden">'
         . '<label>Leave this field empty<input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label></div>'
         . '<input type="hidden" name="_hp_ts" value="' . e($ts . '.' . $sig) . '">';
}

/**
 * Validate the honeypot. Pass $_POST or a decoded JSON array.
 * Fails if the trap field is filled, the signature is forged, the form
 * was submitted faster than $minSeconds, or is older than $maxAge.
 */
function honeypot_passed(array $data, int $minSeconds = 3, int $maxAge = 7200): bool
{
    if (trim((string) ($data['website'] ?? '')) !== '') {
        return false;
    }
    $parts = explode('.', (string) ($data['_hp_ts'] ?? ''), 2);
    if (count($parts) !== 2 || !ctype_digit($parts[0])) {
        return false;
    }
    if (!hash_equals(hash_hmac('sha256', $parts[0], app_subkey('honeypot')), $parts[1])) {
        return false;
    }
    $age = time() - (int) $parts[0];
    return $age >= $minSeconds && $age <= $maxAge;
}

/** Remove CR/LF and control characters (for email headers, filenames...). */
function clean_line(string $value, int $maxLength = 255): string
{
    $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
    return mb_substr(trim($value), 0, $maxLength);
}

/**
 * Text typed by a visitor, for emails sent to an address that visitor chose. Without this,
 * anyone could use the booking form to mail their own links to strangers from your domain.
 */
function without_links(?string $text): string
{
    return (string) preg_replace('~(?:\b[a-z][a-z0-9+.-]*://|\bwww\.)\S+|\b(?:[a-z0-9-]+\.)+[a-z]{2,}/\S*~iu', '[link removed]', (string) $text);
}

/** Normalize and validate an email address; returns null if invalid. Quoted local parts are refused on purpose. */
function valid_email(string $email): ?string
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || strlen($email) > 190 || !preg_match('/^[^\s"<>(),:;\\\\\[\]]+@[a-z0-9.-]+$/u', $email)) {
        return null;
    }
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
}

// =====================================================================
// 7. DATE & TIMEZONE
// =====================================================================

/** Site default timezone (Settings → General), defaults to America/Los_Angeles. */
function site_tz(): DateTimeZone
{
    $name = (string) setting('timezone', 'America/Los_Angeles');
    return new DateTimeZone(valid_timezone($name) ? $name : 'America/Los_Angeles');
}

/** A user's personal timezone, falling back to the site default. */
function user_tz(?array $user): DateTimeZone
{
    $name = (string) ($user['timezone'] ?? '');
    return $name !== '' && valid_timezone($name) ? new DateTimeZone($name) : site_tz();
}

/**
 * "Context" timezone used for display: the signed-in user's timezone in the
 * admin panel (set by Auth), otherwise the site default.
 */
function host_tz(?DateTimeZone $set = null): DateTimeZone
{
    static $tz = null;
    if ($set !== null) {
        $tz = $set;
    }
    return $tz ??= site_tz();
}

/** Is this a valid IANA timezone identifier? */
function valid_timezone(string $tz): bool
{
    static $list = null;
    $list ??= array_flip(DateTimeZone::listIdentifiers());
    return isset($list[$tz]) || $tz === 'UTC';
}

/** Parse a UTC DATETIME string from MySQL into an immutable UTC object. */
function utc_dt(string|DateTimeInterface $value): DateTimeImmutable
{
    if ($value instanceof DateTimeInterface) {
        return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
    }
    return new DateTimeImmutable($value, new DateTimeZone('UTC'));
}

/** Format a UTC instant for MySQL storage. */
function db_dt(DateTimeInterface $dt): string
{
    return DateTimeImmutable::createFromInterface($dt)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** Convert to a timezone (string name or object; default: host). */
function in_tz(string|DateTimeInterface $utc, string|DateTimeZone|null $tz = null): DateTimeImmutable
{
    $zone = $tz instanceof DateTimeZone ? $tz : ($tz && valid_timezone($tz) ? new DateTimeZone($tz) : host_tz());
    return utc_dt($utc)->setTimezone($zone);
}

/** "Tuesday, January 5, 2027" */
function fmt_date(string|DateTimeInterface $utc, string|DateTimeZone|null $tz = null): string
{
    return in_tz($utc, $tz)->format('l, F j, Y');
}

/** "9:30 AM" or "09:30" depending on the time_format setting. */
function fmt_time(string|DateTimeInterface $utc, string|DateTimeZone|null $tz = null): string
{
    return in_tz($utc, $tz)->format(setting('time_format', '12h') === '24h' ? 'H:i' : 'g:i A');
}

/** "Tue, Jan 5, 2027 · 9:30 AM – 10:00 AM PST" */
function fmt_range(string|DateTimeInterface $startUtc, string|DateTimeInterface $endUtc, string|DateTimeZone|null $tz = null): string
{
    $s = in_tz($startUtc, $tz);
    $e = in_tz($endUtc, $tz);
    return $s->format('D, M j, Y') . ' · ' . fmt_time($s, $s->getTimezone()) . ' – ' . fmt_time($e, $e->getTimezone()) . ' ' . $e->format('T');
}

/** Friendly timezone label, e.g. "Pacific Time - Los Angeles (GMT-08:00)". */
function timezone_label(string $tz): string
{
    if (!valid_timezone($tz)) {
        return $tz;
    }
    $offset = (new DateTimeImmutable('now', new DateTimeZone($tz)))->format('P');
    $city = str_replace('_', ' ', substr($tz, (int) strrpos($tz, '/') + (str_contains($tz, '/') ? 1 : 0)));
    if (class_exists('IntlTimeZone')) {
        $itz  = IntlTimeZone::createTimeZone($tz);
        $name = $itz ? $itz->getDisplayName(false, IntlTimeZone::DISPLAY_LONG_GENERIC, 'en_US') : '';
        if ($name && !str_starts_with($name, 'GMT')) {
            return sprintf('%s - %s (GMT%s)', $name, $city, $offset);
        }
    }
    return sprintf('%s (GMT%s)', str_replace('_', ' ', $tz), $offset);
}

/** 30 → "30 min", 90 → "1 hr 30 min", 120 → "2 hrs" */
function fmt_duration(int $minutes): string
{
    if ($minutes < 60) {
        return $minutes . ' min';
    }
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    return $h . ' hr' . ($h > 1 ? 's' : '') . ($m ? ' ' . $m . ' min' : '');
}

/** <option> list of all timezones grouped by region, with current GMT offsets. */
function timezone_select_options(string $selected): string
{
    $now    = new DateTimeImmutable('now');
    $groups = [];
    foreach (DateTimeZone::listIdentifiers() as $tz) {
        $region          = str_contains($tz, '/') ? strstr($tz, '/', true) : 'Other';
        $offset          = $now->setTimezone(new DateTimeZone($tz))->format('P');
        $groups[$region][] = [$tz, str_replace(['_', '/'], [' ', ' / '], substr($tz, strlen($region) + 1) ?: $tz) . ' (GMT' . $offset . ')'];
    }
    $html = '';
    foreach ($groups as $region => $zones) {
        $html .= '<optgroup label="' . e($region) . '">';
        foreach ($zones as [$tz, $label]) {
            $html .= '<option value="' . e($tz) . '"' . ($tz === $selected ? ' selected' : '') . '>' . e($label) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

// =====================================================================
// 8. CALENDAR: .ics (RFC 5545), Google & Outlook links
// =====================================================================

/** Escape TEXT values per RFC 5545 §3.3.11. */
function ics_escape(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $text);
}

/** Fold content lines at 75 octets without splitting UTF-8 characters. */
function ics_fold(string $line): string
{
    if (strlen($line) <= 75) {
        return $line;
    }
    $out   = '';
    $chunk = '';
    $limit = 75;
    foreach (mb_str_split($line, 1, 'UTF-8') as $char) {
        if (strlen($chunk) + strlen($char) > $limit) {
            $out  .= $chunk . "\r\n ";
            $chunk = '';
            $limit = 74; // continuation lines start with a space
        }
        $chunk .= $char;
    }
    return $out . $chunk;
}

/** UTC timestamp in iCalendar basic format: 20270105T173000Z */
function ics_dt(string|DateTimeInterface $value): string
{
    return utc_dt($value)->format('Ymd\THis\Z');
}

/** Quote a parameter value (CN="...") — DQUOTE is not allowed inside. */
function ics_param(string $value): string
{
    return '"' . str_replace(['"', "\r", "\n"], ["'", ' ', ' '], $value) . '"';
}

/**
 * Build one VEVENT as an array of unfolded lines.
 *
 * $ev keys: uid, start, end (UTC string|DateTime), summary, description?,
 *           location?, url?, sequence?, status? (CONFIRMED|TENTATIVE|CANCELLED),
 *           organizer? ['email','name'], attendees? [['email','name','partstat']],
 *           created?, last_modified?, transp? (OPAQUE|TRANSPARENT), alarm_minutes?
 */
function ics_event(array $ev): array
{
    $lines   = ['BEGIN:VEVENT'];
    $lines[] = 'UID:' . $ev['uid'];
    $lines[] = 'DTSTAMP:' . ics_dt(new DateTimeImmutable('now', new DateTimeZone('UTC')));
    $lines[] = 'DTSTART:' . ics_dt($ev['start']);
    $lines[] = 'DTEND:' . ics_dt($ev['end']);
    $lines[] = 'SEQUENCE:' . (int) ($ev['sequence'] ?? 0);
    $lines[] = 'SUMMARY:' . ics_escape((string) $ev['summary']);

    if (!empty($ev['description'])) {
        $lines[] = 'DESCRIPTION:' . ics_escape((string) $ev['description']);
    }
    if (!empty($ev['location'])) {
        $lines[] = 'LOCATION:' . ics_escape((string) $ev['location']);
    }
    if (!empty($ev['url'])) {
        $lines[] = 'URL:' . str_replace(["\r", "\n"], '', (string) $ev['url']);
    }
    $lines[] = 'STATUS:' . strtoupper((string) ($ev['status'] ?? 'CONFIRMED'));
    $lines[] = 'TRANSP:' . strtoupper((string) ($ev['transp'] ?? 'OPAQUE'));

    if (!empty($ev['created'])) {
        $lines[] = 'CREATED:' . ics_dt($ev['created']);
    }
    if (!empty($ev['last_modified'])) {
        $lines[] = 'LAST-MODIFIED:' . ics_dt($ev['last_modified']);
    }

    if (!empty($ev['organizer']['email'])) {
        $o = $ev['organizer'];
        $lines[] = 'ORGANIZER' . (!empty($o['name']) ? ';CN=' . ics_param((string) $o['name']) : '')
                 . ':mailto:' . clean_line((string) $o['email']);
    }
    foreach ($ev['attendees'] ?? [] as $a) {
        if (empty($a['email'])) {
            continue;
        }
        $lines[] = 'ATTENDEE'
                 . (!empty($a['name']) ? ';CN=' . ics_param((string) $a['name']) : '')
                 . ';ROLE=REQ-PARTICIPANT;CUTYPE=INDIVIDUAL'
                 . ';PARTSTAT=' . strtoupper((string) ($a['partstat'] ?? 'ACCEPTED'))
                 . ';RSVP=FALSE:mailto:' . clean_line((string) $a['email']);
    }

    if (!empty($ev['alarm_minutes']) && strtoupper((string) ($ev['status'] ?? '')) !== 'CANCELLED') {
        $lines[] = 'BEGIN:VALARM';
        $lines[] = 'ACTION:DISPLAY';
        $lines[] = 'DESCRIPTION:' . ics_escape('Reminder: ' . $ev['summary']);
        $lines[] = 'TRIGGER:-PT' . (int) $ev['alarm_minutes'] . 'M';
        $lines[] = 'END:VALARM';
    }

    $lines[] = 'END:VEVENT';
    return $lines;
}

/**
 * Wrap events into a full VCALENDAR document (CRLF line endings, folded).
 * $method: 'REQUEST' | 'CANCEL' | 'PUBLISH' | null (subscription feed)
 * Times are always UTC, so no VTIMEZONE block is needed.
 */
function ics_calendar(array $events, ?string $method = 'PUBLISH', array $calendarProps = []): string
{
    $host  = (string) (parse_url((string) config('base_url'), PHP_URL_HOST) ?: 'localhost');
    $lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//' . $host . '//Scheduler ' . APP_VERSION . '//EN',
        'CALSCALE:GREGORIAN',
    ];
    if ($method !== null) {
        $lines[] = 'METHOD:' . strtoupper($method);
    }
    foreach ($calendarProps as $name => $value) {
        $lines[] = $name . ':' . $value;
    }
    foreach ($events as $event) {
        array_push($lines, ...ics_event($event));
    }
    $lines[] = 'END:VCALENDAR';

    return implode("\r\n", array_map('ics_fold', $lines)) . "\r\n";
}

/** Globally unique, stable iCalendar UID for a booking. */
function booking_ics_uid(array $booking): string
{
    $host = (string) (parse_url((string) config('base_url'), PHP_URL_HOST) ?: 'localhost');
    return ($booking['ics_uid'] ?? $booking['uid']) . '@' . $host;
}

/**
 * ORGANIZER for invites: the booking's host (host_email/host_name come from
 * BookingService::find()). Falls back to the site's organizer settings.
 */
function ics_organizer(array $booking = []): array
{
    return [
        'email' => ($booking['host_email'] ?? null) ?: (setting('organizer_email') ?? setting('admin_notify_email') ?? (string) setting('mail_from_email', '')),
        'name'  => (string) (($booking['host_name'] ?? null) ?: setting('site_name', 'Scheduler')),
    ];
}

/** Decoded intake answers: [['label' => .., 'answer' => ..], ...] */
function booking_answers(array $booking): array
{
    $raw = $booking['answers'] ?? null;
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? array_values(array_filter($data, static fn ($a) => is_array($a) && isset($a['label']))) : [];
}

/** Answers as "Label: answer" lines (for .ics, CSV and plain text). */
function booking_answers_text(array $booking): string
{
    $lines = [];
    foreach (booking_answers($booking) as $a) {
        $lines[] = $a['label'] . ': ' . ($a['answer'] === '' ? '—' : $a['answer']);
    }
    return implode("\n", $lines);
}

/**
 * Map a booking row to an ics_event() array.
 *
 * $booking needs: uid, start_utc, end_utc, event_title, status, client_name,
 *   client_email, and optionally client_phone, client_notes, location,
 *   ics_sequence, created_at, updated_at.
 * $audience: 'client' (invite sent to the client) or 'host' (your copy / feed).
 * $opts: manage_url, with_people (bool, default true), alarm_minutes.
 */
function booking_ics_event(array $booking, string $audience = 'client', array $opts = []): array
{
    $host    = (string) (($booking['host_name'] ?? null) ?: setting('site_name', 'Host'));
    $status  = (string) ($booking['status'] ?? 'confirmed');
    $icsStat = match ($status) {
        'pending'                  => 'TENTATIVE',
        'cancelled', 'rescheduled' => 'CANCELLED',
        default                    => 'CONFIRMED',
    };

    if ($audience === 'host') {
        $summary = ($status === 'pending' ? '[Pending] ' : '') . $booking['event_title'] . ': ' . $booking['client_name'];
        $desc    = "Booked by: {$booking['client_name']} <{$booking['client_email']}>";
        if (!empty($booking['client_phone'])) {
            $desc .= "\nPhone: {$booking['client_phone']}";
        }
        if (!empty($booking['client_timezone'])) {
            $desc .= "\nClient timezone: {$booking['client_timezone']}";
        }
        if (!empty($booking['client_notes'])) {
            $desc .= "\n\nNotes:\n{$booking['client_notes']}";
        }
        if ($answers = booking_answers_text($booking)) {
            $desc .= "\n\n" . $answers;
        }
        $desc .= "\n\nManage: " . url('admin/bookings.php', ['view' => (int) ($booking['id'] ?? 0)]);
    } else {
        $summary = $booking['event_title'] . ' with ' . $host;
        $desc    = ($status === 'pending' ? "Awaiting confirmation.\n\n" : '')
                 . "{$booking['event_title']} with {$host}.";
        if (!empty($booking['client_notes'])) {
            $desc .= "\n\nYour notes:\n" . without_links($booking['client_notes']);
        }
        if ($answers = booking_answers_text($booking)) {
            $desc .= "\n\n" . without_links($answers);
        }
        if (!empty($opts['manage_url'])) {
            $desc .= "\n\nNeed to make a change? Reschedule or cancel:\n{$opts['manage_url']}";
        }
    }

    $event = [
        'uid'           => booking_ics_uid($booking),
        'start'         => $booking['start_utc'],
        'end'           => $booking['end_utc'],
        'summary'       => $summary,
        'description'   => $desc,
        'location'      => $booking['location'] ?? '',
        'sequence'      => (int) ($booking['ics_sequence'] ?? 0),
        'status'        => $icsStat,
        'created'       => $booking['created_at'] ?? null,
        'last_modified' => $booking['updated_at'] ?? null,
        'alarm_minutes' => $opts['alarm_minutes'] ?? 15,
    ];

    if ($opts['with_people'] ?? true) {
        $event['organizer'] = ics_organizer($booking);
        $event['attendees'] = [[
            'email'    => $booking['client_email'],
            'name'     => $booking['client_name'],
            'partstat' => $status === 'pending' ? 'TENTATIVE' : 'ACCEPTED',
        ]];
    }

    return $event;
}

/**
 * Complete .ics document for one booking.
 *   booking_ics($b, 'REQUEST')  → new/updated booking email invite
 *   booking_ics($b, 'CANCEL')   → cancellation email (status forced to CANCELLED)
 *   booking_ics($b, 'PUBLISH')  → file download from the confirmation page
 */
function booking_ics(array $booking, string $method = 'REQUEST', string $audience = 'client', array $opts = []): string
{
    $method = strtoupper($method);
    if ($method === 'CANCEL') {
        $booking['status'] = 'cancelled';
    }
    if ($method === 'PUBLISH') {
        // Plain imports should not look like invitations in Outlook/Apple.
        $opts['with_people'] = $opts['with_people'] ?? false;
    }
    return ics_calendar([booking_ics_event($booking, $audience, $opts)], $method);
}

/** "Add to Google Calendar" link (opens a prefilled event form). */
function google_calendar_url(array $booking, array $opts = []): string
{
    $ev = booking_ics_event($booking, 'client', $opts + ['with_people' => false]);
    $params = [
        'action'   => 'TEMPLATE',
        'text'     => $ev['summary'],
        'dates'    => ics_dt($ev['start']) . '/' . ics_dt($ev['end']),
        'details'  => $ev['description'],
        'location' => (string) $ev['location'],
    ];
    if (!empty($booking['client_timezone']) && valid_timezone((string) $booking['client_timezone'])) {
        $params['ctz'] = $booking['client_timezone'];
    }
    return 'https://calendar.google.com/calendar/render?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

/** "Add to Outlook.com / Microsoft 365" link. */
function outlook_calendar_url(array $booking, array $opts = [], bool $office365 = false): string
{
    $ev = booking_ics_event($booking, 'client', $opts + ['with_people' => false]);
    $params = [
        'path'     => '/calendar/action/compose',
        'rru'      => 'addevent',
        'subject'  => $ev['summary'],
        'startdt'  => utc_dt($ev['start'])->format('Y-m-d\TH:i:s\Z'),
        'enddt'    => utc_dt($ev['end'])->format('Y-m-d\TH:i:s\Z'),
        'body'     => $ev['description'],
        'location' => (string) $ev['location'],
    ];
    $base = $office365 ? 'https://outlook.office.com' : 'https://outlook.live.com';
    return $base . '/calendar/0/deeplink/compose?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

/**
 * One-click "Add to calendar" links for a booking:
 * ['google' => .., 'outlook' => .., 'office365' => .., 'ics' => ..|null]
 * The .ics link needs the client's manage token (it is the download key).
 */
function calendar_links(array $booking, ?string $token = null): array
{
    $opts = $token ? ['manage_url' => manage_url($token)] : [];
    return [
        'google'    => google_calendar_url($booking, $opts),
        'outlook'   => outlook_calendar_url($booking, $opts),
        'office365' => outlook_calendar_url($booking, $opts, true),
        'ics'       => $token ? url('confirmed.php', ['token' => $token, 'download' => 'ics']) : null,
    ];
}

/** Stream an .ics file to the browser and stop. */
function ics_download(string $ics, string $filename = 'invite.ics'): never
{
    $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename) ?: 'invite.ics';
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($ics));
    header('Cache-Control: private, no-store');
    echo $ics;
    exit;
}

// =====================================================================
// 8b. BRANDING, UPLOADS, USERS & EXPORT (v2)
// =====================================================================

/** Home-screen label (max 12 characters): the setting, or the site name shortened at a word. */
function app_short_name(): string
{
    $short = trim((string) setting('pwa_short_name', ''));
    if ($short !== '') {
        return $short;
    }
    $name = trim((string) setting('site_name', 'Scheduler')) ?: 'Scheduler';
    if (mb_strlen($name) <= 12) {
        return $name;
    }
    $out = '';
    foreach (preg_split('/\s+/u', $name) ?: [] as $word) {
        $try = trim($out . ' ' . $word);
        if (mb_strlen($try) > 12) {
            break;
        }
        $out = $try;
    }
    return $out !== '' ? $out : mb_substr($name, 0, 12);
}

/** Validated primary brand color (#RRGGBB). */
function brand_hex(): string
{
    $c = (string) setting('brand_color', '#4F46E5');
    return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtoupper($c) : '#4F46E5';
}

/**
 * Tailwind-style shades generated from one brand color, as "r g b" triplets
 * so classes like bg-brand-600/20 keep working with opacity.
 */
function brand_palette(?string $hex = null): array
{
    $hex = ltrim($hex ?? brand_hex(), '#');
    [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    $mix = static function (float $t, int $to) use ($r, $g, $b): string {
        return implode(' ', array_map(static fn ($c) => (string) (int) round($c + ($to - $c) * $t), [$r, $g, $b]));
    };
    return [
        50  => $mix(0.92, 255),
        100 => $mix(0.84, 255),
        200 => $mix(0.68, 255),
        500 => $mix(0.18, 255),
        600 => "$r $g $b",
        700 => $mix(0.16, 0),
    ];
}

/** <style> block defining --brand-* CSS variables (safe: values are numeric). */
function brand_style_tag(): string
{
    $css = ':root{';
    foreach (brand_palette() as $shade => $rgb) {
        $css .= "--brand-{$shade}:{$rgb};";
    }
    return '<style>' . $css . '--brand-hex:' . brand_hex() . ';}</style>';
}

/** Public URL of a file inside /uploads (path is stored relative). */
function upload_url(?string $relative): ?string
{
    if (!$relative || !preg_match('#^[a-z]+/[A-Za-z0-9_-]+\.(png|jpe?g|webp|gif)$#', $relative)) {
        return null;
    }
    return is_file(ROOT_DIR . '/uploads/' . $relative) ? url('uploads/' . $relative) : null;
}

function logo_url(): ?string
{
    return upload_url(setting('logo_path'));
}

function avatar_url(?array $user): ?string
{
    return $user ? upload_url($user['avatar_path'] ?? null) : null;
}

/** Initials avatar or photo, as HTML. $size: Tailwind size classes. */
function avatar_html(?array $user, string $size = 'h-10 w-10 text-sm', string $extra = ''): string
{
    $name = trim((string) ($user['name'] ?? '?'));
    if ($src = avatar_url($user)) {
        return '<img src="' . e($src) . '" alt="' . e($name) . '" class="' . $size . ' flex-none rounded-full object-cover ' . $extra . '">';
    }
    $parts    = preg_split('/\s+/', $name) ?: [$name];
    $initials = mb_strtoupper(mb_substr($parts[0], 0, 1) . (count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : ''));
    return '<span class="' . $size . ' grid flex-none place-items-center rounded-full bg-gradient-to-br from-brand-500 to-brand-700 font-bold text-white ' . $extra . '">' . e($initials) . '</span>';
}

/** Public host page: /u/{username} */
function user_url(string $username): string
{
    return config('clean_urls', true) ? url('u/' . rawurlencode($username)) : url('u.php', ['username' => $username]);
}

/** Is the username format valid? (3–60 chars, a-z 0-9 and hyphens) */
function valid_username(string $u): bool
{
    return (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]{1,58}[a-z0-9])$/', $u)
        && !in_array($u, ['admin', 'api', 'book', 'manage', 'feed', 'uploads', 'assets', 'app', 'sql', 'u', 'install', 'upgrade', 'cron'], true);
}

/** Team members for dropdowns (id => row). */
function team_users(bool $activeOnly = false): array
{
    static $cache = [];
    $key = $activeOnly ? 'a' : 'all';
    if (!isset($cache[$key])) {
        $cache[$key] = [];
        foreach (Database::fetchAll('SELECT id, name, email, username, role, is_active, avatar_path, timezone FROM users' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY name') as $u) {
            $cache[$key][(int) $u['id']] = $u;
        }
    }
    return $cache[$key];
}

/**
 * Which user's records an admin page shows.
 * Staff: always themselves. Super Admin: ?user=ID, or null for "all"
 * ($allowAll) / themselves (when a single user is required).
 */
function scope_user_id(bool $allowAll = true, string $param = 'user'): ?int
{
    if (!Auth::isAdmin()) {
        return Auth::id();
    }
    $req = (int) ($_GET[$param] ?? $_POST[$param] ?? 0);
    if ($req > 0 && isset(team_users()[$req])) {
        return $req;
    }
    return $allowAll ? null : Auth::id();
}

/** "Team member" dropdown for Super Admins (GET form auto-submits). */
function user_filter_html(?int $selected, bool $allowAll = true, array $keep = []): string
{
    if (!Auth::isAdmin() || count(team_users()) < 2) {
        return '';
    }
    $html = '<form method="get" class="flex items-center gap-2">';
    foreach ($keep as $k => $v) {
        if ($v !== null && $v !== '') {
            $html .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
        }
    }
    $html .= '<select name="user" class="field w-56" onchange="this.form.submit()" aria-label="Team member">';
    if ($allowAll) {
        $html .= '<option value="">All team members</option>';
    }
    foreach (team_users() as $id => $u) {
        $html .= '<option value="' . $id . '"' . ($selected === $id ? ' selected' : '') . '>' . e($u['name']) . ($u['is_active'] ? '' : ' (inactive)') . '</option>';
    }
    return $html . '</select><noscript><button class="btn btn-secondary btn-sm">Go</button></noscript></form>';
}

/**
 * Parse a weekly-hours form: $input[dow][i] = ['start' => 'HH:MM', 'end' => 'HH:MM'].
 * "23:59" as an end time means end of day (stored as 24:00:00).
 * @return array{0: array<array{0:int,1:string,2:string}>, 1: string[]} [rows, errors]
 */
function parse_weekly_rules(mixed $input): array
{
    $days   = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    $input  = is_array($input) ? $input : [];
    $rows   = [];
    $errors = [];
    $time = static function (string $v, bool $isEnd): ?string {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $v)) {
            return null;
        }
        $v = substr($v, 0, 5);
        return ($isEnd && $v === '23:59') ? '24:00:00' : $v . ':00';
    };
    for ($dow = 0; $dow <= 6; $dow++) {
        $ranges = [];
        foreach ((array) ($input[$dow] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $s = $time((string) ($r['start'] ?? ''), false);
            $e = $time((string) ($r['end'] ?? ''), true);
            if ($s === null || $e === null || $e <= $s) {
                $errors[] = $days[$dow] . ': each block needs a start time before its end time.';
                continue 2;
            }
            $ranges[] = [$s, $e];
        }
        usort($ranges, static fn ($a, $b) => strcmp($a[0], $b[0]));
        for ($i = 1, $n = count($ranges); $i < $n; $i++) {
            if ($ranges[$i][0] < $ranges[$i - 1][1]) {
                $errors[] = $days[$dow] . ': time blocks overlap.';
                continue 2;
            }
        }
        if (count($ranges) > 12) {
            $errors[] = $days[$dow] . ': too many time blocks.';
            continue;
        }
        foreach ($ranges as [$s, $e]) {
            $rows[] = [$dow, $s, $e];
        }
    }
    return [$rows, array_values(array_unique($errors))];
}

/** DB rows → [dow => [['09:00','17:00'], ...]] for the weekly builder. */
function weekly_rules_for_form(array $dbRows): array
{
    $out = [];
    foreach ($dbRows as $r) {
        $out[(int) $r['day_of_week']][] = [
            substr((string) $r['start_time'], 0, 5),
            str_starts_with((string) $r['end_time'], '24:') ? '23:59' : substr((string) $r['end_time'], 0, 5),
        ];
    }
    return $out;
}

/** Reminder offsets in minutes, largest first (Notifications → Reminders). */
function reminder_offsets(): array
{
    $out = [];
    foreach (explode(',', (string) setting('reminder_offsets', '')) as $v) {
        $v = (int) trim($v);
        if ($v >= 5 && $v <= 20160) {
            $out[$v] = $v;
        }
    }
    rsort($out);
    return array_slice(array_values($out), 0, 6);
}

/** 1440 → "24 hours", 60 → "1 hour", 15 → "15 minutes", 10080 → "7 days" */
function fmt_offset(int $minutes): string
{
    if ($minutes % 1440 === 0 && $minutes >= 2880) {
        return ($minutes / 1440) . ' days';
    }
    if ($minutes % 60 === 0) {
        $h = $minutes / 60;
        return $h . ' hour' . ($h === 1 ? '' : 's');
    }
    return $minutes . ' minutes';
}

/** External calendar providers: label + default color. */
function calendar_providers(): array
{
    return [
        'google'    => ['Google Calendar', '#4285F4'],
        'microsoft' => ['Microsoft Outlook', '#0A64AD'],
        'apple'     => ['Apple iCloud', '#111827'],
        'other'     => ['Other (.ics)', '#64748B'],
    ];
}

/** Small provider logo (inline SVG, static markup). */
function provider_icon(string $provider, string $class = 'h-4 w-4'): string
{
    return match ($provider) {
        'google'    => '<svg class="' . $class . ' flex-none" viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M22 12.2c0-.7-.1-1.4-.2-2H12v3.8h5.6a4.8 4.8 0 01-2.1 3.1v2.6h3.4c2-1.8 3.1-4.5 3.1-7.5z"/><path fill="#34A853" d="M12 22c2.8 0 5.2-.9 6.9-2.5l-3.4-2.6c-.9.6-2.1 1-3.5 1-2.7 0-5-1.8-5.8-4.3H2.7v2.7A10 10 0 0012 22z"/><path fill="#FBBC05" d="M6.2 13.6a6 6 0 010-3.8V7.1H2.7a10 10 0 000 9.2l3.5-2.7z"/><path fill="#EA4335" d="M12 6c1.5 0 2.9.5 4 1.5l3-3A10 10 0 002.7 7.1l3.5 2.7C7 7.8 9.3 6 12 6z"/></svg>',
        'microsoft' => '<svg class="' . $class . ' flex-none" viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="12" height="14" rx="2" fill="#0A64AD"/><path fill="#fff" d="M8 8.5c-1.7 0-2.8 1.4-2.8 3.5s1.1 3.5 2.8 3.5 2.8-1.4 2.8-3.5S9.7 8.5 8 8.5zm0 5.6c-.8 0-1.3-.8-1.3-2.1S7.2 9.9 8 9.9s1.3.8 1.3 2.1-.5 2.1-1.3 2.1z"/><path fill="#28A8EA" d="M14 8h7a1 1 0 011 1v7a1 1 0 01-1 1h-7z"/></svg>',
        'apple'     => '<svg class="' . $class . ' flex-none text-slate-900" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M16.37 12.6c-.02-2.2 1.8-3.26 1.88-3.31a4.04 4.04 0 00-3.18-1.72c-1.35-.14-2.64.8-3.33.8-.69 0-1.74-.78-2.87-.76a4.24 4.24 0 00-3.58 2.18c-1.53 2.65-.39 6.57 1.1 8.72.73 1.05 1.6 2.23 2.73 2.19 1.1-.05 1.51-.71 2.84-.71 1.32 0 1.7.71 2.86.69 1.18-.02 1.93-1.07 2.65-2.13a9.3 9.3 0 001.2-2.47 3.83 3.83 0 01-2.3-3.48zM14.2 6.12a3.8 3.8 0 00.88-2.75 3.9 3.9 0 00-2.54 1.31 3.64 3.64 0 00-.9 2.65 3.22 3.22 0 002.56-1.21z"/></svg>',
        default     => '<svg class="' . $class . ' flex-none text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/></svg>',
    };
}

/** "5 minutes ago", "3 hours ago", "Dec 3" (for UTC DATETIME strings). */
function time_ago(?string $utc): string
{
    if (!$utc) {
        return 'never';
    }
    $d = time() - strtotime($utc . ' UTC');
    return match (true) {
        $d < 60     => 'just now',
        $d < 3600   => (int) floor($d / 60) . ' min ago',
        $d < 86400  => (int) floor($d / 3600) . ' h ago',
        $d < 604800 => (int) floor($d / 86400) . ' d ago',
        default     => in_tz($utc)->format('M j'),
    };
}

/** CSV cell safe against spreadsheet formula injection. */
function csv_cell(mixed $v): string
{
    $v = (string) ($v ?? '');
    // Also after leading spaces or line breaks, and the full-width forms some spreadsheets accept.
    if (preg_match('/^[\s\x00\x{00A0}\x{FEFF}]*[=+\-@|%\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|^[\t\r\n]/u', $v)) {
        $v = "'" . $v;
    }
    return $v;
}

// =====================================================================
// 9. LOGGING
// =====================================================================

/** Append a line to app/storage/logs/{channel}.log (never log secrets). */
function log_message(string $channel, string $message): void
{
    $channel = preg_replace('/[^a-z0-9_-]/i', '', $channel) ?: 'app';
    $dir     = STORAGE_DIR . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $file = $dir . '/' . $channel . '.log';
    if (@filesize($file) > 2 * 1024 * 1024) {   // logs hold client addresses: keep at most two files of 2 MB
        @rename($file, $dir . '/' . $channel . '.1.log');
    }
    @file_put_contents(
        $file,
        '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . str_replace(["\r", "\n"], ' ', $message) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}


/** Is this a Microsoft Teams join link? */
function is_teams_url(string $url): bool
{
    return (bool) preg_match('#^https://(teams\.microsoft\.com|teams\.live\.com|teams\.cloud\.microsoft|([a-z0-9-]+\.)?teams\.microsoft\.us)/[^\s<>"]+$#i', $url);
}

/** event_types.auto_meet: 0 = none, 1 = Google Meet, 2 = Microsoft Teams. */
function meeting_label(int $kind): string
{
    return [1 => 'Google Meet', 2 => 'Microsoft Teams'][$kind] ?? '';
}

/** Location as HTML: a plain web address (such as a Meet link) becomes clickable. */
function location_html(?string $location): string
{
    $l = trim((string) $location);
    return preg_match('#^https://[^\s<>"]+$#i', $l) ? '<a href="' . e($l) . '" target="_blank" rel="noopener noreferrer" class="font-medium text-brand-600 hover:underline">' . (is_teams_url($l) ? 'Join the Microsoft Teams meeting' : e($l)) . '</a>' : e($l);
}

// ---------------------------------------------------------------------
// Embedding (v3)
// ---------------------------------------------------------------------

/** True when the page was opened inside the <iframe> embed (?embed=1). */
function embed_mode(): bool
{
    return ($_GET['embed'] ?? '') === '1';
}

/** Keep ?embed=1 on internal links while embedded. */
function with_embed(string $url): string
{
    return embed_mode() ? $url . (str_contains($url, '?') ? '&' : '?') . 'embed=1' : $url;
}

/**
 * Framing + content security headers. Default: same-origin framing only. $embeddable=true
 * lets any site frame the page (public booking pages) when the admin allows it.
 *
 * The Tailwind CDN needs inline styles and scripts, so this policy cannot stop inline
 * code. It does stop scripts from other servers, plugins, <base> tricks and forms or
 * background requests that would send data elsewhere.
 */
function frame_headers(bool $embeddable): void
{
    if (headers_sent()) {
        return;
    }
    $embed = $embeddable && setting_bool('embed_allowed', true);
    $embed ? header_remove('X-Frame-Options') : header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.tailwindcss.com; "
        . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data: blob:; "
        . "connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self' https://accounts.google.com https://login.microsoftonline.com"
        . (config('dev_allow_private_urls', false) ? ' http://127.0.0.1:*' : '') . '; frame-ancestors ' . ($embed ? '*' : "'self'"));
    if (config('force_https', false) && is_https()) {
        header('Strict-Transport-Security: max-age=15552000');   // 180 days, this host only
    }
}
