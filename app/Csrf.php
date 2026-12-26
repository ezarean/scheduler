<?php
declare(strict_types=1);

/**
 * CSRF protection (synchronizer token, one per session).
 *
 *   <form method="post"> <?= Csrf::field() ?> ... </form>
 *   Csrf::validate();                 // top of any POST handler
 *
 * For fetch()/JSON requests, send the token in an "X-CSRF-Token" header:
 *   <meta name="csrf-token" content="<?= e(Csrf::token()) ?>">
 */
final class Csrf
{
    public const FIELD  = '_csrf';
    public const HEADER = 'HTTP_X_CSRF_TOKEN';

    /** Current session token (created on first use). */
    public static function token(): string
    {
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /** Hidden input for HTML forms. */
    public static function field(): string
    {
        return '<input type="hidden" name="' . self::FIELD . '" value="' . e(self::token()) . '">';
    }

    /** Meta tag for JavaScript requests. */
    public static function meta(): string
    {
        return '<meta name="csrf-token" content="' . e(self::token()) . '">';
    }

    /** True when the supplied token matches and the request origin is ours. */
    public static function check(?string $token = null): bool
    {
        $token ??= $_POST[self::FIELD] ?? ($_SERVER[self::HEADER] ?? null);

        if (!is_string($token) || $token === '' || empty($_SESSION['csrf_token'])) {
            return false;
        }
        if (!hash_equals((string) $_SESSION['csrf_token'], $token)) {
            return false;
        }
        return self::originMatches();
    }

    /**
     * Abort with 403 unless the token is valid.
     * Call at the top of every state-changing (POST) request.
     */
    public static function validate(?string $token = null): void
    {
        if (self::check($token)) {
            return;
        }

        if (defined('IS_API') && IS_API) {
            json_response(['ok' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
        }

        http_response_code(403);
        flash('error', 'Your session expired or the form was already submitted. Please try again.');
        $back = $_SERVER['HTTP_REFERER'] ?? '';
        redirect(is_internal_url($back) ? $back : '');
    }

    /**
     * Stateless token for public booking widgets. Embedded pages live in a
     * third-party iframe where SameSite=Lax session cookies are not sent, so a
     * session token cannot work there. This one is an HMAC of a timestamp
     * (valid 12 h) and is only accepted together with a matching Origin.
     */
    public static function publicToken(): string
    {
        $ts = (string) time();
        return 'p.' . $ts . '.' . hash_hmac('sha256', 'csrf-public|' . $ts, app_subkey('csrf-public'));
    }

    public static function publicMeta(): string
    {
        return '<meta name="csrf-token" content="' . e(self::publicToken()) . '">';
    }

    /** Like validate(), but also accepts a valid public token (client-facing APIs only). */
    public static function validatePublic(?string $token = null): void
    {
        $token ??= $_POST[self::FIELD] ?? ($_SERVER[self::HEADER] ?? null);
        if (is_string($token) && str_starts_with($token, 'p.')) {
            if (self::checkPublic($token)) {
                return;
            }
            $token = '';   // fall through to the standard failure response
        }
        self::validate($token);
    }

    private static function checkPublic(string $token): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || !ctype_digit($parts[1])) {
            return false;
        }
        $ts  = (int) $parts[1];
        $now = time();
        if ($ts > $now + 300 || $now - $ts > 43200) {
            return false;
        }
        $expected = hash_hmac('sha256', 'csrf-public|' . $parts[1], app_subkey('csrf-public'));
        if (!hash_equals($expected, $parts[2])) {
            return false;
        }
        // Strict: the browser must tell us the request came from our own pages.
        $origin   = $_SERVER['HTTP_ORIGIN'] ?? '';
        $expected = strtolower((string) parse_url((string) config('base_url'), PHP_URL_HOST));
        return $origin !== '' && $origin !== 'null'
            && strtolower((string) parse_url($origin, PHP_URL_HOST)) === $expected;
    }

    /** Invalidate and rotate the token (e.g. after logout). */
    public static function rotate(): void
    {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    /**
     * Defense in depth: if the browser sends Origin (or Referer), it must
     * match the configured site host.
     */
    private static function originMatches(): bool
    {
        $expected = strtolower((string) parse_url((string) config('base_url'), PHP_URL_HOST));
        if ($expected === '') {
            return true;
        }

        $source = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
        if ($source === '' || $source === 'null') {
            // Some privacy tools strip both headers; the token alone still protects us.
            return $source === '';
        }

        return strtolower((string) parse_url($source, PHP_URL_HOST)) === $expected;
    }
}
