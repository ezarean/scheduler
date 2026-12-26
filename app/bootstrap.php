<?php
/**
 * Application bootstrap — include this first on every PHP entry point.
 *
 *   require __DIR__ . '/app/bootstrap.php';          // public pages
 *   require dirname(__DIR__) . '/app/bootstrap.php'; // admin/*, api/*
 *
 * Optional flags, defined BEFORE the require:
 *   define('IS_API', true);        // errors are returned as JSON
 *   define('SKIP_SESSION', true);  // no session (e.g. the iCal feed)
 */
declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('This application requires PHP 8.1 or newer.');
}

define('APP_DIR', __DIR__);
define('ROOT_DIR', dirname(__DIR__));
define('STORAGE_DIR', APP_DIR . '/storage');
define('APP_VERSION', '3.3.0');
define('SCHEMA_VERSION', 8);

// ---------------------------------------------------------------------
// Not installed yet?
// ---------------------------------------------------------------------
if (!is_file(APP_DIR . '/config.php')) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Setup required</title>'
       . '<body style="font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;background:#f8fafc;color:#0f172a">'
       . '<div style="text-align:center"><h1 style="font-size:1.25rem">Setup required</h1>'
       . '<p style="color:#475569">This scheduler has not been installed yet. Open <code>install.php</code> in your browser to begin.</p></div>';
    exit;
}

// ---------------------------------------------------------------------
// Core runtime settings
// ---------------------------------------------------------------------
require APP_DIR . '/helpers.php';

// All PHP date math runs in UTC; the host timezone is applied explicitly
// with DateTimeZone (see host_tz()), so PST/PDT switches are always exact.
date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

if (!is_dir(STORAGE_DIR . '/logs')) {
    @mkdir(STORAGE_DIR . '/logs', 0750, true);
}

error_reporting(E_ALL);
ini_set('display_errors', config('debug', false) ? '1' : '0');
ini_set('log_errors', '1');
ini_set('zend.exception_ignore_args', '1');   // stack traces must never contain passwords
ini_set('error_log', STORAGE_DIR . '/logs/php-error.log');

// ---------------------------------------------------------------------
// Class autoloader: app/ClassName.php
// ---------------------------------------------------------------------
spl_autoload_register(static function (string $class): void {
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $class)) {
        return;
    }
    $file = APP_DIR . '/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// ---------------------------------------------------------------------
// Global error handling: log everything, show nothing sensitive
// ---------------------------------------------------------------------
set_exception_handler(static function (Throwable $e): void {
    error_log(sprintf(
        '[%s] Uncaught %s: %s in %s:%d',
        gmdate('c'), get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()
    ));

    if (!headers_sent()) {
        http_response_code(500);
    }

    if (defined('IS_API') && IS_API) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'error' => 'Server error. Please try again.']);
        return;
    }

    $detail = config('debug', false)
        ? '<pre style="text-align:left;white-space:pre-wrap;font-size:12px;color:#b91c1c">' . e((string) $e) . '</pre>'
        : '';
    echo '<!doctype html><meta charset="utf-8"><title>Something went wrong</title>'
       . '<body style="font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;background:#f8fafc;color:#0f172a">'
       . '<div style="max-width:640px;padding:24px;text-align:center"><h1 style="font-size:1.25rem">Something went wrong</h1>'
       . '<p style="color:#475569">An unexpected error occurred. Please try again in a moment.</p>' . $detail . '</div>';
});

// ---------------------------------------------------------------------
// Database must match this code version (v1 → v2 upgrade gate)
// ---------------------------------------------------------------------
if (!defined('IS_UPGRADER') && (int) (SettingsStore::all()['schema_version'] ?? 1) < SCHEMA_VERSION) {
    http_response_code(503);
    header('Retry-After: 600');
    if (defined('IS_API') && IS_API) {
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['ok' => false, 'error' => 'Down for a short upgrade. Please try again in a few minutes.']));
    }
    $isAdminArea = str_contains((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/admin/');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Upgrade required</title>'
       . '<body style="font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;background:#f8fafc;color:#0f172a">'
       . '<div style="max-width:460px;padding:24px;text-align:center">'
       . ($isAdminArea
            ? '<h1 style="font-size:1.25rem">Database upgrade required</h1><p style="color:#475569">The new version\'s files are in place. Run the one-click upgrade to update your database. Your data is backed up first and nothing is deleted.</p>'
              . '<a href="' . e(url('upgrade_v3.php')) . '" style="display:inline-block;margin-top:12px;background:#4f46e5;color:#fff;padding:10px 18px;border-radius:10px;text-decoration:none;font-weight:600">Open upgrade_v3.php</a>'
            : '<h1 style="font-size:1.25rem">Back in a few minutes</h1><p style="color:#475569">We are upgrading the booking system. Please try again shortly.</p>')
       . '</div>';
    exit;
}

// ---------------------------------------------------------------------
// Optional HTTPS enforcement (set 'force_https' => true in config.php)
// ---------------------------------------------------------------------
if (config('force_https', false) && !is_https() && PHP_SAPI !== 'cli') {
    $host = (string) parse_url((string) config('base_url'), PHP_URL_HOST);
    $uri  = $_SERVER['REQUEST_URI'] ?? '/';
    if ($host !== '') {
        header('Location: https://' . $host . $uri, true, 301);
        exit;
    }
}

// ---------------------------------------------------------------------
// Framing: same-origin only by default. Public booking pages opt in to
// being embedded on other sites via frame_headers(true).
// ---------------------------------------------------------------------
if (PHP_SAPI !== 'cli') {
    frame_headers(false);
}

// ---------------------------------------------------------------------
// Hardened session
// ---------------------------------------------------------------------
if (!(defined('SKIP_SESSION') && SKIP_SESSION) && PHP_SAPI !== 'cli') {
    start_secure_session();
}

/**
 * Start the session with secure cookie flags.
 * HttpOnly + SameSite=Lax always; Secure whenever the request is HTTPS.
 */
function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.gc_maxlifetime', '2592000'); // 30 days for "keep me signed in"; Auth enforces the real limits

    // Use a private save path when possible (shared /tmp is readable by
    // other accounts on some badly configured hosts).
    $savePath = STORAGE_DIR . '/sessions';
    if (!is_dir($savePath)) {
        @mkdir($savePath, 0700, true);
    }
    if (is_dir($savePath) && is_writable($savePath)) {
        session_save_path($savePath);
        // Probabilistic GC for our own folder.
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
    }

    $path = (string) (parse_url((string) config('base_url'), PHP_URL_PATH) ?: '/');
    $path = rtrim($path, '/') . '/';

    session_name('SCHEDSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => $path,
        'domain'   => '',
        // Also when the site is https but a proxy in front of PHP hides that.
        'secure'   => is_https() || str_starts_with(strtolower((string) config('base_url')), 'https://'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();

    // Rotate the session ID every 30 minutes to limit fixation windows.
    $now = time();
    if (!isset($_SESSION['_created'])) {
        $_SESSION['_created'] = $now;
    } elseif ($now - (int) $_SESSION['_created'] > 1800) {
        session_regenerate_id(true);
        $_SESSION['_created'] = $now;
        if (!empty($_SESSION['auth_remember'])) {
            Auth::persistCookie();   // regenerating sent a session-only cookie
        }
    }
}
