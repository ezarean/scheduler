<?php
/**
 * Scheduler — one-time installer.
 *
 * 1. Checks the server (PHP 8.1+, pdo_mysql, intl, mbstring, openssl, folders)
 * 2. Imports sql/schema.sql into your MySQL/MariaDB database
 * 3. Creates the admin account (password_hash) and default settings
 *    (timezone America/Los_Angeles), plus sample event types & hours
 * 4. Generates the encryption key, the private iCal feed token and the cron token
 *    (tokens are stored hashed + encrypted) and shows feed URL + cron command
 * 5. Writes app/config.php, then locks itself (app/storage/install.lock)
 *    and tries to delete this file.
 *
 * Kept PHP 7.4-parsable on purpose so an old PHP shows a clear message
 * instead of a blank page.
 */
declare(strict_types=1);

define('INSTALL_DIR', __DIR__);
define('APP_DIR', __DIR__ . '/app');
define('STORAGE_DIR', APP_DIR . '/storage');
define('CONFIG_FILE', APP_DIR . '/config.php');
define('LOCK_FILE', STORAGE_DIR . '/install.lock');
define('SCHEMA_FILE', __DIR__ . '/sql/schema.sql');
define('MIN_PHP', '8.1.0');

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function installer_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

// =====================================================================
// LOCK: once installed, this file does nothing at all.
// =====================================================================
if (is_file(LOCK_FILE) || is_file(CONFIG_FILE)) {
    http_response_code(403);
    render_page('Installer locked', '
        <div class="text-center py-6">
            <div class="mx-auto mb-5 grid h-14 w-14 place-items-center rounded-2xl bg-slate-900 text-white shadow-lg">
                <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/></svg>
            </div>
            <h1 class="text-xl font-semibold text-slate-900">Installation is locked</h1>
            <p class="mt-2 text-sm text-slate-500">This scheduler is already installed. For security, delete <code class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-700">install.php</code> from your server.</p>
            <a href="admin/login.php" class="mt-6 inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 transition">Go to admin login →</a>
        </div>', 0);
    exit;
}

// =====================================================================
// Session + CSRF for the installer itself
// =====================================================================
session_name('SCHEDINSTALL');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => installer_is_https(),
    'httponly' => true,
    'samesite' => 'Lax',
]);
ini_set('session.use_strict_mode', '1');
session_start();
if (empty($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(32));
}

// =====================================================================
// Requirements
// =====================================================================
function check_requirements(): array
{
    if (!is_dir(STORAGE_DIR)) {
        @mkdir(STORAGE_DIR, 0750, true);
    }
    $phpOk = version_compare(PHP_VERSION, MIN_PHP, '>=');

    return [
        ['PHP ' . MIN_PHP . ' or newer', $phpOk, true, 'You have PHP ' . PHP_VERSION . '. Change it in cPanel → MultiPHP Manager.'],
        ['PDO MySQL extension (pdo_mysql)', extension_loaded('pdo_mysql'), true, 'Enable in cPanel → Select PHP Version → Extensions.'],
        ['Intl extension (intl)', extension_loaded('intl'), true, 'Enable in cPanel → Select PHP Version → Extensions.'],
        ['Multibyte strings (mbstring)', extension_loaded('mbstring'), true, 'Enable in cPanel → Select PHP Version → Extensions.'],
        ['OpenSSL extension (openssl)', extension_loaded('openssl'), true, 'Needed for encrypted SMTP and secret storage.'],
        ['JSON extension', function_exists('json_encode'), true, ''],
        ['app/ folder is writable', is_writable(APP_DIR), true, 'Set app/ permissions to 755 in File Manager.'],
        ['app/storage/ folder is writable', is_dir(STORAGE_DIR) && is_writable(STORAGE_DIR), true, 'Create app/storage with permissions 755.'],
        ['sql/schema.sql is present', is_readable(SCHEMA_FILE), true, 'Upload the sql/ folder.'],
        ['Core files uploaded (app/*.php)', is_file(APP_DIR . '/bootstrap.php') && is_file(APP_DIR . '/Database.php') && is_file(APP_DIR . '/Auth.php'), true, 'Upload the complete app/ folder.'],
        ['uploads/ folder is writable (logo & photos)', is_dir(INSTALL_DIR . '/uploads') && is_writable(INSTALL_DIR . '/uploads'), false, 'Set uploads/ permissions to 755 to allow logo and profile photo uploads.'],
        ['GD image library (resizes uploads)', function_exists('imagecreatetruecolor'), false, 'Optional. Enable "gd" in cPanel → Select PHP Version → Extensions.'],
        ['XML (Apple iCloud sync)', extension_loaded('dom'), false, 'Enable "dom" / "xml" in cPanel → Select PHP Version → Extensions.'],
        ['cURL (calendar sync, Telegram, webhooks)', extension_loaded('curl'), false, 'Enable "curl" in cPanel → Select PHP Version → Extensions.'],
        ['Secure connection (HTTPS)', installer_is_https(), false, 'Needed to install the app on phones. Enable AutoSSL in cPanel first, then open this page again with https://.'],
    ];
}

function requirements_pass(array $reqs): bool
{
    foreach ($reqs as $r) {
        if ($r[2] && !$r[1]) {
            return false;
        }
    }
    return true;
}

function detect_base_url(): string
{
    $scheme = installer_is_https() ? 'https' : 'http';
    $host   = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) {
        $host = 'localhost';
    }
    $dir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php')));
    $dir = rtrim($dir, '/.');
    return $scheme . '://' . strtolower($host) . $dir;
}

// =====================================================================
// SQL helpers
// =====================================================================
/** Split a schema file into statements (comments removed). */
function split_sql(string $sql): array
{
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);
    $sql = preg_replace('#/\*.*?\*/#s', '', $sql);
    $clean = [];
    foreach (explode("\n", $sql) as $line) {
        $trim = ltrim($line);
        if ($trim === '' || strpos($trim, '--') === 0 || strpos($trim, '#') === 0) {
            continue;
        }
        // Strip trailing "-- comment" (our schema has no "--" inside strings).
        $clean[] = preg_replace('/\s--\s.*$/', '', $line);
    }
    $parts = preg_split('/;\s*(\n|$)/', implode("\n", $clean));
    return array_values(array_filter(array_map('trim', $parts), 'strlen'));
}

function server_version_ok(PDO $pdo, ?string &$label = null): bool
{
    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $label   = $version;
    if (stripos($version, 'mariadb') !== false) {
        return version_compare(preg_replace('/^(\d+\.\d+\.\d+).*/', '$1', $version), '10.2.1', '>=');
    }
    return version_compare(preg_replace('/^(\d+\.\d+\.\d+).*/', '$1', $version), '5.7.8', '>=');
}

// =====================================================================
// Database connection with cPanel-friendly error messages
// =====================================================================
/** Connect + version check. On failure fills $errors[field] and returns null. */
function installer_connect(array $in, array &$errors, ?string &$versionLabel = null): ?PDO
{
    require_once APP_DIR . '/Database.php';
    try {
        $pdo = Database::connect($in['db_host'], (int) $in['db_port'], $in['db_name'], $in['db_user'], $in['db_pass']);
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        if (stripos($msg, 'Access denied') !== false && stripos($msg, 'to database') !== false) {
            $errors['db_name'] = 'This user cannot open that database. Check the full database name (e.g. "myacct_scheduler"), then in cPanel → MySQL Databases → "Add User To Database" give the user ALL PRIVILEGES.';
        } elseif (stripos($msg, 'Access denied') !== false) {
            $errors['db_user'] = 'Access denied. Check the username and password. On cPanel both usually start with your account prefix, e.g. "myacct_scheduler".';
        } elseif (stripos($msg, 'Unknown database') !== false) {
            $errors['db_name'] = 'Database not found. Create it in cPanel → MySQL Databases. The full name includes your prefix, e.g. "myacct_scheduler".';
        } elseif (stripos($msg, 'getaddrinfo') !== false || stripos($msg, 'Name or service not known') !== false) {
            $errors['db_host'] = 'Host not found. On cPanel the host is almost always "localhost".';
        } elseif (stripos($msg, 'Connection refused') !== false || stripos($msg, 'timed out') !== false || stripos($msg, "Can't connect") !== false) {
            $errors['db_host'] = 'The database server did not answer. Use "localhost" and port 3306 unless your host says otherwise.';
        } else {
            $errors['db_host'] = 'Could not connect: ' . $msg;
        }
        return null;
    }
    if (!server_version_ok($pdo, $versionLabel)) {
        $errors['db_host'] = "Your database server ({$versionLabel}) is too old. MySQL 5.7.8+ or MariaDB 10.2.1+ is required.";
        return null;
    }
    return $pdo;
}

/** AES-256-GCM, identical to encrypt_secret() in app/helpers.php. */
function installer_encrypt(string $plain, string $appKeyB64): string
{
    $key = hash_hmac('sha256', 'secret-encryption', base64_decode($appKeyB64, true), true);
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return 'v1:' . base64_encode($iv . $tag . $ct);
}

const SCHEDULER_TABLES = ['users', 'event_types', 'availability_rules', 'event_availability_rules', 'blocked_dates', 'bookings', 'settings', 'login_attempts', 'rate_limits', 'calendar_accounts', 'external_calendars', 'booking_sync', 'external_events', 'notifications', 'sent_reminders', 'user_settings', 'user_recovery_codes'];

// =====================================================================
// The installation itself
// =====================================================================
function run_install(array $in, array &$errors): ?array
{
    require_once APP_DIR . '/Auth.php';

    // ---- connect ------------------------------------------------------
    $versionLabel = '';
    $pdo = installer_connect($in, $errors, $versionLabel);
    if ($pdo === null) {
        return null;
    }

    // ---- refuse to overwrite existing data unless asked ---------------
    $ours     = SCHEDULER_TABLES;
    $existing = array_map('strtolower', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    $clash    = array_values(array_intersect($ours, $existing));
    if ($clash && empty($in['overwrite'])) {
        $errors['overwrite'] = 'This database already contains scheduler tables (' . implode(', ', $clash) . '). Tick "Replace existing tables" to wipe them, or use an empty database.';
        return null;
    }

    // ---- import schema ------------------------------------------------
    $schema = (string) file_get_contents(SCHEMA_FILE);
    try {
        foreach (split_sql($schema) as $statement) {
            $pdo->exec($statement);
        }
    } catch (Throwable $e) {
        $errors['db_host'] = 'Importing the schema failed: ' . $e->getMessage();
        return null;
    }

    // ---- admin, settings, sample data ---------------------------------
    $feedToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $appKey    = base64_encode(random_bytes(32));
    try {
        $pdo->beginTransaction();

        $username = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) (@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $in['admin_name']) ?: $in['admin_name']))), '-');
        if (strlen($username) < 3) {
            $username = 'admin';
        }
        $username = substr($username, 0, 50);
        $stmt = $pdo->prepare(
            "INSERT INTO users (name, email, password_hash, role, username, feed_token_hash, feed_token_enc)
             VALUES (?, ?, ?, 'admin', ?, ?, ?)"
        );
        $stmt->execute([$in['admin_name'], $in['admin_email'], Auth::hash($in['admin_password']), $username, hash('sha256', $feedToken), installer_encrypt($feedToken, $appKey)]);
        $userId = (int) $pdo->lastInsertId();
        $cronToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $settings = [
            'site_name'            => $in['site_name'],

            'timezone'             => $in['timezone'],
            'mail_from_email'      => $in['mail_from_email'],
            'mail_from_name'       => $in['site_name'],
            'mail_transport'       => 'smtp',     // set up in Settings → Email delivery (falls back to mail())
            'cron_token_hash'      => hash('sha256', $cronToken),
            'cron_token_enc'       => installer_encrypt($cronToken, $appKey),
        ];
        $set = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        foreach ($settings as $k => $v) {
            $set->execute([$k, $v]);
        }

        if (!empty($in['sample_data'])) {
            // Mon–Fri, 9:00–17:00 in the host timezone
            $rule = $pdo->prepare('INSERT INTO availability_rules (user_id, day_of_week, start_time, end_time) VALUES (?, ?, ?, ?)');
            for ($d = 1; $d <= 5; $d++) {
                $rule->execute([$userId, $d, '09:00:00', '17:00:00']);
            }
            $evt = $pdo->prepare(
                'INSERT INTO event_types (user_id, title, slug, description, location, color, duration_minutes, buffer_after_minutes, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $evt->execute([$userId, '15 Minute Intro Call', '15min', 'A quick call to get to know each other and see how I can help.', 'Phone or video call', '#0EA5E9', 15, 5, 1]);
            $evt->execute([$userId, '30 Minute Consultation', '30min', 'A focused session to dig into your questions and next steps.', 'Video call', '#4F46E5', 30, 10, 2]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errors['admin_email'] = 'Could not create the admin account: ' . $e->getMessage();
        return null;
    }

    // ---- write config.php ---------------------------------------------
    $config = [
        'base_url'     => $in['base_url'],
        'force_https'  => strpos($in['base_url'], 'https://') === 0,
        'trust_proxy'  => false,   // set true only behind Cloudflare / a reverse proxy
        'clean_urls'   => true,    // set false if /book/... links return 404 (no mod_rewrite)
        'debug'        => false,   // never true on a live site
        'app_key'      => $appKey,
        'db'           => [
            'host' => $in['db_host'],
            'port' => (int) $in['db_port'],
            'name' => $in['db_name'],
            'user' => $in['db_user'],
            'pass' => $in['db_pass'],
        ],
        'installed_at' => gmdate('c'),
    ];
    $php = "<?php\n"
         . "// Generated by install.php on " . gmdate('Y-m-d H:i:s') . " UTC.\n"
         . "// Keep this file private. app_key encrypts stored secrets: do not change it after setup.\n"
         . "declare(strict_types=1);\n\n"
         . 'return ' . var_export($config, true) . ";\n";

    $tmp = CONFIG_FILE . '.tmp';
    if (@file_put_contents($tmp, $php, LOCK_EX) === false || !@rename($tmp, CONFIG_FILE)) {
        @unlink($tmp);
        $errors['base_url'] = 'Database is ready, but app/config.php could not be written. Make app/ writable (755) and run the installer again with "Replace existing tables" ticked.';
        return null;
    }
    // A reinstall must not keep using the previous config (and its key) from PHP's code cache.
    clearstatcache(true, CONFIG_FILE);
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(CONFIG_FILE, true);
    }
    @chmod(CONFIG_FILE, 0640);

    // ---- storage folders + lock ---------------------------------------
    foreach ([STORAGE_DIR . '/logs', STORAGE_DIR . '/sessions'] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
    }
    @file_put_contents(LOCK_FILE, json_encode([
        'installed_at' => gmdate('c'),
        'php'          => PHP_VERSION,
        'db_server'    => $versionLabel,
    ], JSON_PRETTY_PRINT), LOCK_EX);

    // Best effort: remove this installer (and the v2 upgrader, not needed on a new site).
    $deleted = @unlink(__FILE__);
    @unlink(INSTALL_DIR . '/upgrade_v3.php');

    // End the installer session.
    $_SESSION = [];
    session_destroy();

    $base = rtrim($in['base_url'], '/');
    return [
        'base_url'   => $base,
        'admin_url'  => $base . '/admin/login.php',
        'username'   => $username,
        'public_url' => $base . '/',
        'feed_url'   => $base . '/feed.php?token=' . $feedToken,
        'feed_clean' => $base . '/feed/' . $feedToken . '.ics',
        'webcal_url' => preg_replace('#^https?://#', 'webcal://', $base) . '/feed/' . $feedToken . '.ics',
        'cron_php'   => 'php -q ' . INSTALL_DIR . '/cron.php >/dev/null 2>&1',
        'cron_http'  => 'curl -fsS "' . $base . '/cron.php?token=' . $cronToken . '" >/dev/null 2>&1',
        'https'      => strpos($base, 'https://') === 0,
        'deleted'    => $deleted,
        'db_server'  => $versionLabel,
    ];
}

// =====================================================================
// Request handling
// =====================================================================
$reqs     = check_requirements();
$canRun   = requirements_pass($reqs);
$errors   = [];
$result   = null;
$hostOnly = preg_replace('/^www\./', '', preg_replace('/:\d+$/', '', (string) parse_url(detect_base_url(), PHP_URL_HOST)));

$defaults = [
    'db_host'         => 'localhost',
    'db_port'         => '3306',
    'db_name'         => '',
    'db_user'         => '',
    'db_pass'         => '',
    'base_url'        => detect_base_url(),
    'site_name'       => 'Book a Meeting',
    'timezone'        => 'America/Los_Angeles',
    'admin_name'      => '',
    'admin_email'     => '',
    'mail_from_email' => 'no-reply@' . ($hostOnly ?: 'example.com'),
    'overwrite'       => '',
    'sample_data'     => '1',
];
$in = $defaults;

// AJAX: "Test connection" button (works only until the installer locks itself).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'test_db') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals((string) $_SESSION['install_csrf'], (string) ($_POST['_csrf'] ?? ''))) {
        echo json_encode(['ok' => false, 'message' => 'Your session expired. Reload this page and try again.']);
        exit;
    }
    if (!$canRun) {
        echo json_encode(['ok' => false, 'message' => 'Fix the server requirements in step 1 first.']);
        exit;
    }
    $_SESSION['db_tests'] = (int) ($_SESSION['db_tests'] ?? 0) + 1;
    if ($_SESSION['db_tests'] > 30) {
        echo json_encode(['ok' => false, 'message' => 'Too many attempts. Reload the page to try again.']);
        exit;
    }
    $t = [];
    foreach (['db_host', 'db_port', 'db_name', 'db_user'] as $k) {
        $t[$k] = isset($_POST[$k]) && is_string($_POST[$k]) ? trim($_POST[$k]) : '';
    }
    $t['db_pass'] = isset($_POST['db_pass']) && is_string($_POST['db_pass']) ? $_POST['db_pass'] : '';
    if ($t['db_host'] === '' || $t['db_name'] === '' || $t['db_user'] === '') {
        echo json_encode(['ok' => false, 'message' => 'Fill in host, database name and username first.']);
        exit;
    }
    if (!ctype_digit($t['db_port'])) {
        $t['db_port'] = '3306';
    }
    $errs = [];
    $ver  = '';
    $pdo  = installer_connect($t, $errs, $ver);
    if ($pdo === null) {
        echo json_encode(['ok' => false, 'field' => (string) key($errs), 'message' => (string) reset($errs)]);
        exit;
    }
    $existing = array_map('strtolower', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    $clash    = array_values(array_intersect(SCHEDULER_TABLES, $existing));
    echo json_encode([
        'ok'       => true,
        'message'  => 'Connected successfully to ' . $ver . '.',
        'warning'  => $clash ? 'This database already has scheduler tables. Tick "Replace existing tables" to overwrite them, or use an empty database.' : '',
    ]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = (string) ($_POST['_csrf'] ?? '');
    if (!hash_equals((string) $_SESSION['install_csrf'], $token)) {
        $errors['_form'] = 'Your session expired. Please submit the form again.';
    } elseif (!$canRun) {
        $errors['_form'] = 'Fix the server requirements first.';
    } else {
        foreach (array_keys($defaults) as $k) {
            $in[$k] = isset($_POST[$k]) && is_string($_POST[$k]) ? trim($_POST[$k]) : '';
        }
        $in['db_pass']        = isset($_POST['db_pass']) && is_string($_POST['db_pass']) ? $_POST['db_pass'] : ''; // not trimmed
        $in['admin_password'] = isset($_POST['admin_password']) && is_string($_POST['admin_password']) ? $_POST['admin_password'] : '';
        $confirm              = isset($_POST['admin_password_confirm']) && is_string($_POST['admin_password_confirm']) ? $_POST['admin_password_confirm'] : '';
        $in['admin_email']    = strtolower($in['admin_email']);
        $in['mail_from_email'] = strtolower($in['mail_from_email']);
        $in['base_url']       = rtrim($in['base_url'], '/');

        // ---- validation ------------------------------------------------
        if ($in['db_host'] === '' || !preg_match('/^[A-Za-z0-9.\-_:]+$/', $in['db_host'])) {
            $errors['db_host'] = 'Enter a valid host (usually "localhost").';
        }
        if (!ctype_digit($in['db_port']) || (int) $in['db_port'] < 1 || (int) $in['db_port'] > 65535) {
            $errors['db_port'] = 'Enter a valid port (usually 3306).';
        }
        if (!preg_match('/^[A-Za-z0-9_$\-]{1,64}$/', $in['db_name'])) {
            $errors['db_name'] = 'Enter the database name from cPanel (letters, numbers, underscore).';
        }
        if ($in['db_user'] === '' || strlen($in['db_user']) > 80) {
            $errors['db_user'] = 'Enter the database username.';
        }
        if (!filter_var($in['base_url'], FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $in['base_url'])) {
            $errors['base_url'] = 'Enter the full site URL, e.g. https://example.com/scheduler';
        }
        if ($in['site_name'] === '' || mb_strlen($in['site_name']) > 100) {
            $errors['site_name'] = 'Enter a site name (max 100 characters).';
        }
        if (!in_array($in['timezone'], DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'] = 'Choose a valid timezone.';
        }
        if ($in['admin_name'] === '' || mb_strlen($in['admin_name']) > 100) {
            $errors['admin_name'] = 'Enter your name.';
        }
        if (!filter_var($in['admin_email'], FILTER_VALIDATE_EMAIL) || strlen($in['admin_email']) > 190) {
            $errors['admin_email'] = 'Enter a valid email address.';
        }
        if (!filter_var($in['mail_from_email'], FILTER_VALIDATE_EMAIL)) {
            $errors['mail_from_email'] = 'Enter a valid sender address (ideally on your own domain).';
        }
        require_once APP_DIR . '/Auth.php';
        if ($problem = Auth::passwordProblem($in['admin_password'])) {
            $errors['admin_password'] = $problem;
        } elseif (!hash_equals($in['admin_password'], $confirm)) {
            $errors['admin_password_confirm'] = 'Passwords do not match.';
        }

        if (!$errors) {
            @set_time_limit(120);
            $result = run_install($in, $errors);
        }
        unset($in['admin_password']);
    }
}

// Which wizard panel to open after a failed submit.
$panelOf = [
    'db_host' => 2, 'db_port' => 2, 'db_name' => 2, 'db_user' => 2, 'db_pass' => 2, 'overwrite' => 2,
    'base_url' => 3, 'site_name' => 3, 'timezone' => 3, 'mail_from_email' => 3,
    'admin_name' => 4, 'admin_email' => 4, 'admin_password' => 4, 'admin_password_confirm' => 4,
];
$startPanel = 1;
foreach (array_keys($errors) as $field) {
    if (isset($panelOf[$field])) {
        $startPanel = $panelOf[$field];
        break;
    }
}
if ($errors && $startPanel === 1 && $canRun) {
    $startPanel = 4;
}

// =====================================================================
// View helpers
// =====================================================================
function field_error(array $errors, string $name): string
{
    return isset($errors[$name])
        ? '<p class="mt-1.5 text-xs font-medium text-rose-600">' . h($errors[$name]) . '</p>'
        : '';
}

function input_class(array $errors, string $name): string
{
    $base = 'block w-full rounded-xl border bg-white px-3.5 py-2.5 text-sm text-slate-900 shadow-sm placeholder:text-slate-400 transition focus:outline-none focus:ring-4 ';
    return $base . (isset($errors[$name])
        ? 'border-rose-300 focus:border-rose-400 focus:ring-rose-100'
        : 'border-slate-200 focus:border-indigo-500 focus:ring-indigo-100');
}

function timezone_options(string $selected): string
{
    $groups = [];
    foreach (DateTimeZone::listIdentifiers() as $tz) {
        $region = strpos($tz, '/') !== false ? substr($tz, 0, (int) strpos($tz, '/')) : 'Other';
        $groups[$region][] = $tz;
    }
    $now  = new DateTimeImmutable('now');
    $html = '';
    foreach ($groups as $region => $zones) {
        $html .= '<optgroup label="' . h($region) . '">';
        foreach ($zones as $tz) {
            $offset = $now->setTimezone(new DateTimeZone($tz))->format('P');
            $html  .= '<option value="' . h($tz) . '"' . ($tz === $selected ? ' selected' : '') . '>'
                    . h(str_replace('_', ' ', $tz)) . ' (GMT' . $offset . ')</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

/** Page shell with Tailwind (CDN) + Inter. $step: 0 = no stepper. */
function render_page(string $title, string $content, int $step = 1, bool $done = false): void
{
    $steps = ['Requirements', 'Database', 'Site', 'Admin'];
    $stepper = '';
    if ($step > 0) {
        $stepper .= '<ol class="mb-8 flex items-center gap-2 text-xs font-medium" id="stepper">';
        foreach ($steps as $i => $label) {
            $n = $i + 1;
            $stepper .= '<li class="flex flex-1 items-center gap-2" data-step-indicator="' . $n . '">'
                      . '<span class="step-dot grid h-7 w-7 flex-none place-items-center rounded-full border text-[11px] font-semibold transition-all duration-300">' . ($done ? '✓' : $n) . '</span>'
                      . '<span class="step-label hidden sm:inline transition-colors">' . h($label) . '</span>'
                      . ($n < count($steps) ? '<span class="step-line h-px flex-1 bg-slate-200 transition-colors duration-300"></span>' : '')
                      . '</li>';
        }
        $stepper .= '</ol>';
    }
    ?>
<!doctype html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= h($title) ?> · Scheduler Setup</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = { theme: { extend: { fontFamily: { sans: ['Inter', 'ui-sans-serif', 'system-ui', 'sans-serif'] } } } };
    </script>
    <style>
        .panel { animation: fadeIn .35s ease both; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
        @media (max-width: 767px) { #wizard input:not([type=checkbox]), #wizard select { font-size: 16px; min-height: 44px; } }
        [data-step-indicator].is-active .step-dot { background:#4f46e5; border-color:#4f46e5; color:#fff; box-shadow:0 0 0 4px #e0e7ff; }
        [data-step-indicator].is-done .step-dot { background:#eef2ff; border-color:#c7d2fe; color:#4338ca; }
        [data-step-indicator].is-done .step-line { background:#c7d2fe; }
        [data-step-indicator].is-active .step-label { color:#0f172a; }
        [data-step-indicator] .step-label { color:#94a3b8; }
        [data-step-indicator] .step-dot { background:#fff; border-color:#e2e8f0; color:#94a3b8; }
    </style>
</head>
<body class="h-full bg-slate-50 font-sans antialiased">
<div class="pointer-events-none fixed inset-0 -z-10 bg-[radial-gradient(ellipse_at_top,_#e0e7ff_0%,_transparent_55%)]"></div>
<main class="mx-auto flex min-h-full max-w-2xl flex-col justify-center px-4 py-10 sm:py-16">
    <div class="mb-6 flex items-center gap-3">
        <div class="grid h-10 w-10 place-items-center rounded-xl bg-indigo-600 text-white shadow-lg shadow-indigo-600/25">
            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/></svg>
        </div>
        <div>
            <p class="text-sm font-semibold text-slate-900">Scheduler</p>
            <p class="text-xs text-slate-500">Setup wizard</p>
        </div>
    </div>
    <div class="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xl shadow-slate-200/50 sm:p-8">
        <?= $stepper ?>
        <?= $content ?>
    </div>
    <p class="mt-6 text-center text-xs text-slate-400">Self-hosted scheduling · PHP <?= h(PHP_VERSION) ?></p>
</main>
</body>
</html>
    <?php
}

// =====================================================================
// SUCCESS SCREEN
// =====================================================================
if ($result !== null) {
    ob_start(); ?>
    <div class="panel">
        <div class="mb-6 flex items-start gap-4">
            <div class="grid h-12 w-12 flex-none place-items-center rounded-2xl bg-emerald-500 text-white shadow-lg shadow-emerald-500/25">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
            </div>
            <div>
                <h1 class="text-xl font-semibold text-slate-900">You're all set!</h1>
                <p class="mt-1 text-sm text-slate-500">Database created on <?= h($result['db_server']) ?>, admin account ready, installer locked.</p>
            </div>
        </div>

        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
            <p class="text-sm font-semibold text-amber-900">Your private calendar feed URL</p>
            <p class="mt-1 text-xs text-amber-800">Subscribe to see your bookings in your calendar. Anyone with this link can see your bookings. You can view or regenerate it any time in Admin → My profile.</p>
            <div class="mt-3 flex items-stretch gap-2">
                <input id="feedUrl" readonly value="<?= h($result['feed_clean']) ?>" class="min-w-0 flex-1 rounded-lg border border-amber-200 bg-white px-3 py-2 font-mono text-xs text-slate-700">
                <button type="button" data-copy="#feedUrl" class="copy-btn rounded-lg bg-slate-900 px-3.5 text-xs font-semibold text-white transition hover:bg-slate-700">Copy</button>
            </div>
            <div class="mt-3 grid gap-1.5 text-xs text-amber-900 sm:grid-cols-2">
                <p><span class="font-semibold">Apple Calendar:</span> File → New Calendar Subscription, or tap <a class="font-semibold underline" href="<?= h($result['webcal_url']) ?>">this webcal link</a>.</p>
                <p><span class="font-semibold">Google Calendar:</span> Other calendars → + → From URL, then paste.</p>
            </div>
            <details class="mt-3 text-xs text-amber-800">
                <summary class="cursor-pointer font-medium">If clean URLs are disabled on your host</summary>
                <input readonly value="<?= h($result['feed_url']) ?>" class="mt-2 w-full rounded-lg border border-amber-200 bg-white px-3 py-2 font-mono text-xs text-slate-700">
            </details>
        </div>

        <div class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-4">
            <p class="text-sm font-semibold text-slate-900">Your cron command</p>
            <p class="mt-1 text-xs text-slate-600">cPanel → <strong>Cron Jobs</strong> → choose <strong>Once Per Fifteen Minutes</strong> (<code>*/15 * * * *</code>) and paste this. It sends reminders and refreshes connected calendars.</p>
            <div class="mt-3 flex items-stretch gap-2">
                <input id="cronCmd" readonly value="<?= h($result['cron_php']) ?>" class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-3 py-2 font-mono text-xs text-slate-700">
                <button type="button" data-copy="#cronCmd" class="copy-btn rounded-lg bg-slate-900 px-3.5 text-xs font-semibold text-white transition hover:bg-slate-700">Copy</button>
            </div>
            <details class="mt-3 text-xs text-slate-600">
                <summary class="cursor-pointer font-medium">If that command does not run on your host, use this one</summary>
                <input readonly value="<?= h($result['cron_http']) ?>" class="mt-2 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 font-mono text-xs text-slate-700">
            </details>
        </div>

        <div class="mt-4 rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-900">
            <p class="font-semibold">Put it on your phone</p>
            <?php if ($result['https']): ?>
            <p class="mt-1 text-xs leading-relaxed">Open <code><?= h($result['admin_url']) ?></code> on your phone and sign in. <strong>iPhone:</strong> Safari → Share → Add to Home Screen. <strong>Android:</strong> Chrome → Install app.</p>
            <?php else: ?>
            <p class="mt-1 text-xs leading-relaxed">Phones only install apps from <strong>https://</strong> sites. Turn on SSL in cPanel → SSL/TLS Status (AutoSSL), then change <code>base_url</code> to https:// and <code>force_https</code> to true in <code>app/config.php</code>.</p>
            <?php endif; ?>
        </div>

        <?php if (!$result['deleted']): ?>
        <div class="mt-4 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
            <span class="font-semibold">Delete install.php now.</span> It is locked and cannot run again, but it could not remove itself. Remove it in cPanel → File Manager.
        </div>
        <?php else: ?>
        <div class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">
            install.php has been removed from your server automatically.
        </div>
        <?php endif; ?>

        <ul class="mt-6 space-y-2 text-sm text-slate-600">
            <li class="flex gap-2"><span class="text-indigo-600">•</span> Sample hours (Mon–Fri 9:00–17:00) and two event types were created if you kept that option on.</li>
            <li class="flex gap-2"><span class="text-indigo-600">•</span> <strong>Next:</strong> Admin → Settings → Email delivery: enter your cPanel mailbox SMTP details and run the test. PHP mail() is used until then.</li>
            <li class="flex gap-2"><span class="text-indigo-600">•</span> Your personal booking page: <code><?= h($result['base_url'] . '/u/' . $result['username']) ?></code></li>
        </ul>

        <div class="mt-8 grid gap-3 sm:grid-cols-2">
            <a href="<?= h($result['admin_url']) ?>" class="flex items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 py-3 text-sm font-semibold text-white shadow-lg shadow-indigo-600/20 transition hover:bg-indigo-500">
                Go to Admin Panel →
            </a>
            <a href="<?= h($result['public_url']) ?>" target="_blank" rel="noopener" class="flex items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-5 py-3 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50">
                View Booking Page ↗
            </a>
        </div>
    </div>
    <script>
        document.querySelectorAll('.copy-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var el = document.querySelector(btn.dataset.copy);
                el.select();
                (navigator.clipboard ? navigator.clipboard.writeText(el.value) : Promise.resolve(document.execCommand('copy')))
                    .then(function () { btn.textContent = 'Copied ✓'; setTimeout(function () { btn.textContent = 'Copy'; }, 1800); });
            });
        });
    </script>
    <?php
    render_page('Installed', (string) ob_get_clean(), 1, true);
    exit;
}

// =====================================================================
// WIZARD
// =====================================================================
ob_start(); ?>
<?php if (isset($errors['_form'])): ?>
    <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= h($errors['_form']) ?></div>
<?php elseif ($errors): ?>
    <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">Please fix the highlighted fields.</div>
<?php endif; ?>

<form method="post" id="wizard" novalidate autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= h($_SESSION['install_csrf']) ?>">

    <!-- STEP 1: requirements -->
    <section class="panel" data-panel="1">
        <h1 class="text-xl font-semibold text-slate-900">Server check</h1>
        <p class="mt-1 text-sm text-slate-500">Making sure your hosting has everything the scheduler needs.</p>
        <ul class="mt-6 divide-y divide-slate-100 rounded-xl border border-slate-200">
            <?php foreach ($reqs as [$label, $ok, $required, $hint]): ?>
            <li class="flex items-start gap-3 px-4 py-3">
                <?php if ($ok): ?>
                    <span class="mt-0.5 grid h-5 w-5 flex-none place-items-center rounded-full bg-emerald-100 text-emerald-600"><svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg></span>
                <?php elseif ($required): ?>
                    <span class="mt-0.5 grid h-5 w-5 flex-none place-items-center rounded-full bg-rose-100 text-rose-600"><svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3.5"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg></span>
                <?php else: ?>
                    <span class="mt-0.5 grid h-5 w-5 flex-none place-items-center rounded-full bg-amber-100 text-xs font-bold text-amber-600">!</span>
                <?php endif; ?>
                <div class="min-w-0">
                    <p class="text-sm font-medium text-slate-800"><?= h($label) ?><?= $required ? '' : ' <span class="font-normal text-slate-400">(recommended)</span>' ?></p>
                    <?php if (!$ok && $hint !== ''): ?><p class="mt-0.5 text-xs text-slate-500"><?= h($hint) ?></p><?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
        <div class="mt-8 flex justify-end">
            <?php if ($canRun): ?>
                <button type="button" data-next class="btn-primary">Continue</button>
            <?php else: ?>
                <a href="install.php" class="btn-secondary">Re-check</a>
            <?php endif; ?>
        </div>
    </section>

    <!-- STEP 2: database -->
    <section class="panel hidden" data-panel="2">
        <h1 class="text-xl font-semibold text-slate-900">Database connection</h1>
        <p class="mt-1 text-sm text-slate-500">Create a database and user in <span class="font-medium text-slate-700">cPanel → MySQL® Databases</span>, add the user to the database with <span class="font-medium text-slate-700">All Privileges</span>, then enter the details here.</p>
        <div class="mt-6 grid gap-4 sm:grid-cols-6">
            <div class="sm:col-span-4">
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="db_host">Host</label>
                <input class="<?= input_class($errors, 'db_host') ?>" id="db_host" name="db_host" value="<?= h($in['db_host']) ?>" required>
                <?= field_error($errors, 'db_host') ?>
            </div>
            <div class="sm:col-span-2">
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="db_port">Port</label>
                <input class="<?= input_class($errors, 'db_port') ?>" id="db_port" name="db_port" value="<?= h($in['db_port']) ?>" inputmode="numeric" required>
                <?= field_error($errors, 'db_port') ?>
            </div>
            <div class="sm:col-span-6">
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="db_name">Database name</label>
                <input class="<?= input_class($errors, 'db_name') ?>" id="db_name" name="db_name" value="<?= h($in['db_name']) ?>" placeholder="cpaneluser_scheduler" required>
                <?= field_error($errors, 'db_name') ?>
            </div>
            <div class="sm:col-span-3">
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="db_user">Username</label>
                <input class="<?= input_class($errors, 'db_user') ?>" id="db_user" name="db_user" value="<?= h($in['db_user']) ?>" placeholder="cpaneluser_admin" required>
                <?= field_error($errors, 'db_user') ?>
            </div>
            <div class="sm:col-span-3">
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="db_pass">Password</label>
                <div class="relative">
                    <input class="<?= input_class($errors, 'db_pass') ?> pr-16" id="db_pass" name="db_pass" type="password" value="<?= h($in['db_pass']) ?>" autocomplete="new-password">
                    <button type="button" data-toggle-pw="db_pass" class="absolute inset-y-0 right-0 px-3 text-xs font-medium text-slate-500 hover:text-slate-800">Show</button>
                </div>
                <?= field_error($errors, 'db_pass') ?>
            </div>
            <div class="sm:col-span-6">
                <div class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 sm:flex-row sm:items-center">
                    <button type="button" id="testDb" class="btn-secondary justify-center">
                        <svg id="testSpin" class="mr-2 hidden h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 00-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                        Test connection
                    </button>
                    <p id="testResult" class="text-sm text-slate-500" aria-live="polite">Check your details before installing.</p>
                </div>
            </div>
            <div class="sm:col-span-6">
                <label class="flex items-start gap-3 rounded-xl border <?= isset($errors['overwrite']) ? 'border-rose-300 bg-rose-50' : 'border-slate-200' ?> p-3.5 text-sm">
                    <input type="checkbox" name="overwrite" value="1" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" <?= $in['overwrite'] ? 'checked' : '' ?>>
                    <span><span class="font-medium text-slate-800">Replace existing tables</span><span class="block text-xs text-slate-500">Only if this database already has scheduler tables. This permanently deletes their data.</span></span>
                </label>
                <?= field_error($errors, 'overwrite') ?>
            </div>
        </div>
        <div class="mt-8 flex justify-between">
            <button type="button" data-prev class="btn-secondary">Back</button>
            <button type="button" data-next class="btn-primary">Continue</button>
        </div>
    </section>

    <!-- STEP 3: site -->
    <section class="panel hidden" data-panel="3">
        <h1 class="text-xl font-semibold text-slate-900">Your booking site</h1>
        <p class="mt-1 text-sm text-slate-500">You can change all of this later in Settings (except the URL, which lives in app/config.php).</p>
        <div class="mt-6 grid gap-4">
            <div>
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="base_url">Site URL</label>
                <input class="<?= input_class($errors, 'base_url') ?>" id="base_url" name="base_url" value="<?= h($in['base_url']) ?>" required>
                <p class="mt-1.5 text-xs text-slate-500">Detected automatically. Use https:// if you have SSL; it will then be enforced.</p>
                <?= field_error($errors, 'base_url') ?>
            </div>
            <div>
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="site_name">Site name</label>
                <input class="<?= input_class($errors, 'site_name') ?>" id="site_name" name="site_name" value="<?= h($in['site_name']) ?>" maxlength="100" required>
                <?= field_error($errors, 'site_name') ?>
            </div>
            <div>
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="timezone">Your timezone</label>
                <select class="<?= input_class($errors, 'timezone') ?>" id="timezone" name="timezone"><?= timezone_options($in['timezone']) ?></select>
                <p class="mt-1.5 text-xs text-slate-500">Your working hours are set in this timezone. Daylight saving (e.g. PST ↔ PDT) is handled automatically.</p>
                <?= field_error($errors, 'timezone') ?>
            </div>
            <div>
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="mail_from_email">Email sender address</label>
                <input class="<?= input_class($errors, 'mail_from_email') ?>" id="mail_from_email" name="mail_from_email" type="email" value="<?= h($in['mail_from_email']) ?>" required>
                <p class="mt-1.5 text-xs text-slate-500">Use an address on your own domain so emails are not marked as spam.</p>
                <?= field_error($errors, 'mail_from_email') ?>
            </div>
            <label class="flex items-start gap-3 rounded-xl border border-slate-200 p-3.5 text-sm">
                <input type="checkbox" name="sample_data" value="1" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" <?= $in['sample_data'] ? 'checked' : '' ?>>
                <span><span class="font-medium text-slate-800">Add starter data</span><span class="block text-xs text-slate-500">Mon–Fri 9:00–17:00 availability plus a 15-min and a 30-min event type.</span></span>
            </label>
        </div>
        <div class="mt-8 flex justify-between">
            <button type="button" data-prev class="btn-secondary">Back</button>
            <button type="button" data-next class="btn-primary">Continue</button>
        </div>
    </section>

    <!-- STEP 4: admin -->
    <section class="panel hidden" data-panel="4">
        <h1 class="text-xl font-semibold text-slate-900">Create your admin account</h1>
        <p class="mt-1 text-sm text-slate-500">You'll use this to sign in to the dashboard. Booking notifications go to this email.</p>
        <div class="mt-6 grid gap-4 sm:grid-cols-2">
            <div class="sm:col-span-2">
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="admin_name">Your name</label>
                <input class="<?= input_class($errors, 'admin_name') ?>" id="admin_name" name="admin_name" value="<?= h($in['admin_name']) ?>" autocomplete="name" required>
                <p class="mt-1.5 text-xs text-slate-500">Shown to clients on your booking page.</p>
                <?= field_error($errors, 'admin_name') ?>
            </div>
            <div class="sm:col-span-2">
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="admin_email">Email</label>
                <input class="<?= input_class($errors, 'admin_email') ?>" id="admin_email" name="admin_email" type="email" value="<?= h($in['admin_email']) ?>" autocomplete="email" required>
                <?= field_error($errors, 'admin_email') ?>
            </div>
            <div>
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="admin_password">Password</label>
                <div class="relative">
                    <input class="<?= input_class($errors, 'admin_password') ?> pr-16" id="admin_password" name="admin_password" type="password" minlength="10" autocomplete="new-password" required>
                    <button type="button" data-toggle-pw="admin_password" class="absolute inset-y-0 right-0 px-3 text-xs font-medium text-slate-500 hover:text-slate-800">Show</button>
                </div>
                <div class="mt-2 h-1 overflow-hidden rounded-full bg-slate-100"><div id="pwMeter" class="h-full w-0 rounded-full bg-rose-400 transition-all duration-300"></div></div>
                <p class="mt-1.5 text-xs text-slate-500">At least 10 characters, with letters and numbers or symbols.</p>
                <?= field_error($errors, 'admin_password') ?>
            </div>
            <div>
                <label class="mb-1.5 block text-sm font-medium text-slate-700" for="admin_password_confirm">Confirm password</label>
                <input class="<?= input_class($errors, 'admin_password_confirm') ?>" id="admin_password_confirm" name="admin_password_confirm" type="password" autocomplete="new-password" required>
                <?= field_error($errors, 'admin_password_confirm') ?>
            </div>
        </div>
        <div class="mt-8 flex justify-between">
            <button type="button" data-prev class="btn-secondary">Back</button>
            <button type="submit" id="installBtn" class="btn-primary">
                <svg id="spinner" class="hidden h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 00-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                <span>Install scheduler</span>
            </button>
        </div>
    </section>
</form>

<style>
    .btn-primary { display:inline-flex; align-items:center; gap:.5rem; border-radius:.75rem; background:#4f46e5; padding:.65rem 1.25rem; font-size:.875rem; font-weight:600; color:#fff; box-shadow:0 8px 20px -6px rgba(79,70,229,.45); transition:all .2s; }
    .btn-primary:hover { background:#4338ca; transform:translateY(-1px); }
    .btn-primary:disabled { opacity:.7; transform:none; cursor:wait; }
    .btn-secondary { display:inline-flex; align-items:center; border-radius:.75rem; border:1px solid #e2e8f0; background:#fff; padding:.65rem 1.1rem; font-size:.875rem; font-weight:600; color:#334155; transition:all .2s; }
    .btn-secondary:hover { background:#f8fafc; }
</style>
<script>
(function () {
    var current = <?= (int) $startPanel ?>;
    var panels = document.querySelectorAll('[data-panel]');
    var dots = document.querySelectorAll('[data-step-indicator]');

    function show(n) {
        current = n;
        panels.forEach(function (p) { p.classList.toggle('hidden', +p.dataset.panel !== n); });
        dots.forEach(function (d) {
            var i = +d.dataset.stepIndicator;
            d.classList.toggle('is-active', i === n);
            d.classList.toggle('is-done', i < n);
        });
        var first = document.querySelector('[data-panel="' + n + '"] .border-rose-300, [data-panel="' + n + '"] input:not([type=hidden]):not([type=checkbox])');
        if (first && n > 1) { setTimeout(function () { first.focus(); }, 50); }
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function panelValid(n) {
        var ok = true;
        document.querySelectorAll('[data-panel="' + n + '"] [required]').forEach(function (el) {
            var bad = !el.value.trim() || (el.type === 'email' && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(el.value.trim()));
            el.classList.toggle('border-rose-300', bad);
            el.classList.toggle('border-slate-200', !bad);
            if (bad && ok) { el.focus(); ok = false; }
        });
        return ok;
    }

    document.querySelectorAll('[data-next]').forEach(function (b) {
        b.addEventListener('click', function () { if (panelValid(current)) show(current + 1); });
    });
    document.querySelectorAll('[data-prev]').forEach(function (b) {
        b.addEventListener('click', function () { show(current - 1); });
    });
    document.querySelectorAll('[data-toggle-pw]').forEach(function (b) {
        b.addEventListener('click', function () {
            var el = document.getElementById(b.dataset.togglePw);
            el.type = el.type === 'password' ? 'text' : 'password';
            b.textContent = el.type === 'password' ? 'Show' : 'Hide';
        });
    });

    var pw = document.getElementById('admin_password'), meter = document.getElementById('pwMeter');
    pw.addEventListener('input', function () {
        var v = pw.value, s = 0;
        if (v.length >= 10) s++; if (v.length >= 14) s++;
        if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
        if (/\d/.test(v)) s++; if (/[^A-Za-z0-9]/.test(v)) s++;
        var colors = ['#fb7185', '#fb7185', '#fbbf24', '#fbbf24', '#34d399', '#10b981'];
        meter.style.width = (s / 5 * 100) + '%';
        meter.style.background = colors[s];
    });

    document.getElementById('wizard').addEventListener('submit', function (e) {
        var p1 = pw.value, p2 = document.getElementById('admin_password_confirm');
        if (!panelValid(4)) { e.preventDefault(); return; }
        if (p1 !== p2.value) { e.preventDefault(); p2.classList.add('border-rose-300'); p2.focus(); return; }
        var btn = document.getElementById('installBtn');
        btn.disabled = true;
        document.getElementById('spinner').classList.remove('hidden');
        btn.querySelector('span').textContent = 'Installing…';
    });

    var testBtn = document.getElementById('testDb'), testOut = document.getElementById('testResult'), testSpin = document.getElementById('testSpin');
    testBtn.addEventListener('click', function () {
        var fd = new FormData();
        fd.append('action', 'test_db');
        fd.append('_csrf', document.querySelector('input[name="_csrf"]').value);
        ['db_host', 'db_port', 'db_name', 'db_user', 'db_pass'].forEach(function (k) {
            var el = document.getElementById(k);
            fd.append(k, el.value);
            el.classList.remove('border-rose-300');
        });
        testBtn.disabled = true; testSpin.classList.remove('hidden');
        testOut.className = 'text-sm text-slate-500'; testOut.textContent = 'Connecting…';
        fetch('install.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.ok) {
                    testOut.className = 'text-sm font-medium text-emerald-700';
                    testOut.textContent = '✓ ' + d.message + (d.warning ? ' ' + d.warning : '');
                    if (d.warning) testOut.className = 'text-sm font-medium text-amber-700';
                } else {
                    testOut.className = 'text-sm font-medium text-rose-700';
                    testOut.textContent = '✗ ' + d.message;
                    var f = d.field && document.getElementById(d.field);
                    if (f) { f.classList.add('border-rose-300'); f.focus(); }
                }
            })
            .catch(function () { testOut.className = 'text-sm font-medium text-rose-700'; testOut.textContent = '✗ The test request failed. Reload and try again.'; })
            .finally(function () { testBtn.disabled = false; testSpin.classList.add('hidden'); });
    });

    show(current);
})();
</script>
<?php
render_page('Install', (string) ob_get_clean(), 1);
