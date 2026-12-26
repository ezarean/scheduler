<?php
declare(strict_types=1);

/**
 * Admin authentication.
 *
 *   $result = Auth::attempt($email, $password);   // 'ok' | '2fa' | 'invalid' | 'locked'
 *   Auth::completeTwoFactor($code);               // second step after '2fa'
 *   Auth::requireLogin();                         // top of every admin page
 *   Auth::requireAdmin();                         // Super Admin only pages
 *   $user = Auth::user();
 *   Auth::isAdmin(); Auth::canAccessUser($ownerId);
 *   Auth::logout();
 */
final class Auth
{
    /** Failed attempts allowed per IP inside the window. */
    private const MAX_IP_FAILURES    = 5;
    /** Failed attempts allowed per email inside the window (slows distributed attacks). */
    private const MAX_EMAIL_FAILURES = 10;
    private const LOCK_WINDOW        = 900;    // 15 minutes
    private const IDLE_TIMEOUT       = 7200;   // 2 hours without activity
    private const ABSOLUTE_TIMEOUT   = 43200;  // 12 hours max per login
    private const REMEMBER_TIMEOUT   = 2592000; // 30 days with "Keep me signed in on this device"
    private const PENDING_TIMEOUT    = 600;    // 10 minutes to enter the 2FA code
    private const HASH_OPTIONS       = ['cost' => 12];

    /** Used when the email is unknown so response time stays constant. */
    private const DUMMY_HASH = '$2y$12$0ROn/EqDUblYxA8EeVQF3.tuz3xPLa3C.UvbjCvdAbC41NhFS0dau';

    /** Changes with the password and with 2FA; sessions with an older value end. */
    private const SIGNATURE = "LEFT(SHA2(CONCAT(password_hash, '|', COALESCE(totp_enabled_at, '')), 256), 32)";

    private static ?array $cachedUser = null;

    /**
     * Check email + password. Returns 'ok', '2fa' (a code is still needed),
     * 'invalid' or 'locked'. The response never reveals whether the email exists.
     */
    public static function attempt(string $email, string $password, bool $remember = false): string
    {
        $user = self::verifyPassword($email, $password);
        if (is_string($user)) {
            return $user;
        }

        // Upgrade the hash transparently if the algorithm/cost changed.
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT, self::HASH_OPTIONS)) {
            Database::execute('UPDATE users SET password_hash = ? WHERE id = ?', [self::hash($password), (int) $user['id']]);
        }

        if (TwoFactor::isEnabled($user)) {
            // Not signed in yet: this session may only answer the 2FA question.
            session_regenerate_id(true);
            unset($_SESSION['auth_user_id'], $_SESSION['csrf_token']);
            $_SESSION['pending_2fa'] = ['user' => (int) $user['id'], 'at' => time(), 'remember' => $remember, 'sig' => self::signature((int) $user['id'])];
            return '2fa';
        }

        self::signIn((int) $user['id'], $remember);
        return 'ok';
    }

    /**
     * Throttled password check, also used by the upgrader. The attempt is recorded
     * BEFORE the password is checked, so parallel requests cannot slip past the limit.
     * @return array|string users row, or 'invalid' | 'locked'
     */
    public static function verifyPassword(string $email, string $password): array|string
    {
        $email = mb_substr(mb_strtolower(trim($email)), 0, 190);
        $ip    = ip_bucket();
        $id    = Database::insert('login_attempts', ['ip_address' => $ip, 'email' => $email, 'success' => 0]);

        if (self::failures('ip_address', $ip, $id) > self::MAX_IP_FAILURES || self::failures('email', $email, $id) > self::MAX_EMAIL_FAILURES) {
            Database::execute('DELETE FROM login_attempts WHERE id = ?', [$id]);   // refused attempts do not extend the lock
            return 'locked';
        }

        $user  = Database::fetch('SELECT * FROM users WHERE email = ? LIMIT 1', [$email]);
        $valid = password_verify($password, $user['password_hash'] ?? self::DUMMY_HASH) && $user !== null && (int) $user['is_active'] === 1;
        if (!$valid) {
            return self::failures('ip_address', $ip, $id) >= self::MAX_IP_FAILURES || self::failures('email', $email, $id) >= self::MAX_EMAIL_FAILURES ? 'locked' : 'invalid';
        }

        Database::execute('UPDATE login_attempts SET success = 1 WHERE id = ?', [$id]);
        // Clear only this person's failures on this network. Clearing the whole IP would let
        // someone with an account of their own reset the counter while guessing another one.
        Database::execute('DELETE FROM login_attempts WHERE ip_address = ? AND email = ? AND success = 0', [$ip, $email]);
        if (random_int(1, 50) === 1) {
            Database::execute('DELETE FROM login_attempts WHERE attempted_at < (UTC_TIMESTAMP() - INTERVAL 30 DAY)');
        }
        return $user;
    }

    private static function failures(string $column, string $value, int $upToId): int
    {
        return (int) Database::value(
            'SELECT COUNT(*) FROM login_attempts WHERE ' . ($column === 'email' ? 'email' : 'ip_address') . ' = ? AND success = 0 AND id <= ?
                AND attempted_at > (UTC_TIMESTAMP() - INTERVAL ? SECOND)',
            [$value, $upToId, self::LOCK_WINDOW]
        );
    }

    /** The user who passed the password step and still owes a 2FA code, or null. */
    public static function pendingUser(): ?array
    {
        $p = $_SESSION['pending_2fa'] ?? null;
        if (!is_array($p) || time() - (int) $p['at'] > self::PENDING_TIMEOUT || !hash_equals((string) $p['sig'], self::signature((int) $p['user']))) {
            unset($_SESSION['pending_2fa']);
            return null;
        }
        $user = Database::fetch('SELECT * FROM users WHERE id = ? AND is_active = 1', [(int) $p['user']]);
        if ($user === null) {
            unset($_SESSION['pending_2fa']);
        }
        return $user;
    }

    public static function cancelPending(): void
    {
        unset($_SESSION['pending_2fa']);
        session_regenerate_id(true);
    }

    /** Second step: 'ok', 'invalid', 'locked' or 'expired'. Accepts an app code or a recovery code. */
    public static function completeTwoFactor(string $code): string
    {
        $user = self::pendingUser();
        if ($user === null) {
            return 'expired';
        }
        $result = TwoFactor::verify($user, $code);
        if ($result === 'locked') {
            self::cancelPending();
        }
        if ($result === 'ok') {
            self::signIn((int) $user['id'], !empty($_SESSION['pending_2fa']['remember']));
        }
        return $result;
    }

    /** Fully signed in from here on. */
    private static function signIn(int $userId, bool $remember): void
    {
        Database::execute('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?', [$userId]);

        // Fresh session ID on privilege change (prevents session fixation).
        session_regenerate_id(true);
        $now = time();
        unset($_SESSION['pending_2fa'], $_SESSION['csrf_token']);   // new CSRF token after login
        $_SESSION['_created']         = $now;
        $_SESSION['auth_user_id']     = $userId;
        $_SESSION['auth_login_at']    = $now;
        $_SESSION['auth_last_seen']   = $now;
        $_SESSION['auth_fingerprint'] = self::fingerprint();
        $_SESSION['auth_remember']    = $remember;
        self::refreshPasswordSignature($userId);
        if ($remember) {
            self::persistCookie();
        }
        self::$cachedUser = null;
    }

    /** Is the current visitor a valid, non-expired admin session? */
    public static function check(): bool
    {
        if (empty($_SESSION['auth_user_id'])) {
            return false;
        }

        $now = time();
        $remember = !empty($_SESSION['auth_remember']);
        $expired = ($now - (int) ($_SESSION['auth_last_seen'] ?? 0)) > ($remember ? self::REMEMBER_TIMEOUT : self::IDLE_TIMEOUT)
            || ($now - (int) ($_SESSION['auth_login_at'] ?? 0)) > ($remember ? self::REMEMBER_TIMEOUT : self::ABSOLUTE_TIMEOUT)
            || !hash_equals((string) ($_SESSION['auth_fingerprint'] ?? ''), self::fingerprint());

        if ($expired) {
            self::logout();
            return false;
        }

        $_SESSION['auth_last_seen'] = $now;
        return true;
    }

    /** Redirect to the login page unless logged in. */
    public static function requireLogin(): void
    {
        if (self::check() && self::user() !== null) {
            self::enforceTwoFactor();
            return;
        }

        if (defined('IS_API') && IS_API) {
            json_response(['ok' => false, 'error' => 'Authentication required.'], 401);
        }

        $next = $_SERVER['REQUEST_URI'] ?? '';
        redirect('admin/login.php' . ($next !== '' ? '?next=' . rawurlencode($next) : ''));
    }

    /** Settings → Security can require 2FA for Super Admins: until it is set up, only the Security page opens. */
    private static function enforceTwoFactor(): void
    {
        $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($page === 'security.php' || !self::isAdmin() || !setting_bool('require_2fa_admins', false) || self::user()['totp_enabled_at'] !== null) {
            return;
        }
        if (defined('IS_API') && IS_API) {
            json_response(['ok' => false, 'error' => 'Set up two-factor authentication first.'], 403);
        }
        redirect('admin/security.php');
    }

    /** The logged-in user row (without password hash), or null. */
    public static function user(): ?array
    {
        if (empty($_SESSION['auth_user_id'])) {
            return null;
        }
        if (self::$cachedUser === null) {
            self::$cachedUser = Database::fetch(
                'SELECT id, name, email, role, username, job_title, bio, avatar_path, timezone, is_active, last_login_at, created_at, totp_enabled_at,
                        ' . self::SIGNATURE . ' AS pw_sig
                   FROM users WHERE id = ? AND is_active = 1',
                [(int) $_SESSION['auth_user_id']]
            );
            // A changed password (or 2FA being turned on or off) signs out every other device.
            if (self::$cachedUser !== null
                && !hash_equals((string) ($_SESSION['auth_pw_sig'] ?? ''), (string) self::$cachedUser['pw_sig'])) {
                self::$cachedUser = null;
            }
            if (self::$cachedUser === null) {
                self::logout();
            } else {
                // Admin pages display times in the signed-in user's timezone.
                host_tz(user_tz(self::$cachedUser));
            }
        }
        return self::$cachedUser;
    }

    /** Is the signed-in user a Super Admin? */
    public static function isAdmin(): bool
    {
        return (self::user()['role'] ?? '') === 'admin';
    }

    /** Super Admins may access anyone's records; staff only their own. */
    public static function canAccessUser(?int $ownerId): bool
    {
        return $ownerId !== null && (self::isAdmin() || $ownerId === self::id());
    }

    /** Require a signed-in Super Admin (403 for staff). */
    public static function requireAdmin(): void
    {
        self::requireLogin();
        if (!self::isAdmin()) {
            if (defined('IS_API') && IS_API) {
                json_response(['ok' => false, 'error' => 'Not allowed.'], 403);
            }
            abort(403, 'Only Super Admins can open this page.');
        }
    }

    /**
     * Stop with 404 unless the current user may access a record owned by $ownerId.
     * 404 (not 403) so staff cannot probe which IDs exist.
     */
    public static function authorizeOwner(?int $ownerId): void
    {
        if (!self::canAccessUser($ownerId)) {
            abort(404, 'Not found.');
        }
    }

    public static function id(): ?int
    {
        return isset($_SESSION['auth_user_id']) ? (int) $_SESSION['auth_user_id'] : null;
    }

    /** Call after the signed-in user changes their own password or 2FA, so this device stays signed in. */
    public static function refreshPasswordSignature(int $userId): void
    {
        $_SESSION['auth_pw_sig'] = self::signature($userId);
        self::$cachedUser = null;
    }

    private static function signature(int $userId): string
    {
        return (string) Database::value('SELECT ' . self::SIGNATURE . ' FROM users WHERE id = ?', [$userId]);
    }

    /** Re-send the session cookie with a 30-day lifetime ("Keep me signed in"). */
    public static function persistCookie(): void
    {
        $p = session_get_cookie_params();
        setcookie(session_name(), (string) session_id(), [
            'expires'  => time() + self::REMEMBER_TIMEOUT,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => true,
            'samesite' => $p['samesite'] ?? 'Lax',
        ]);
    }

    /** Destroy the session completely. */
    public static function logout(): void
    {
        self::$cachedUser = null;
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $p['path'],
                'domain'   => $p['domain'],
                'secure'   => $p['secure'],
                'httponly' => $p['httponly'],
                'samesite' => $p['samesite'] ?? 'Lax',
            ]);
            session_destroy();
        }
    }

    /** Hash a password with the app's standard options. */
    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT, self::HASH_OPTIONS);
    }

    /** Minimal strength rule shared by installer and settings page. Returns error or null. */
    public static function passwordProblem(string $password): ?string
    {
        if (strlen($password) < 10) {
            return 'Password must be at least 10 characters.';
        }
        if (strlen($password) > 72) {   // bcrypt silently ignores everything after 72 bytes
            return 'Password is too long (72 characters at most).';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9\W_]/', $password)) {
            return 'Use a mix of letters and numbers or symbols.';
        }
        return null;
    }

    /** Change the password for a user after verifying the current one. */
    public static function changePassword(int $userId, string $current, string $new): ?string
    {
        if ($problem = self::confirmPassword($userId, $current)) {
            return $problem;
        }
        if ($problem = self::passwordProblem($new)) {
            return $problem;
        }
        Database::execute('UPDATE users SET password_hash = ? WHERE id = ?', [self::hash($new), $userId]);
        self::renewSession($userId);
        return null;
    }

    /** New session ID + signature for this device after a password or 2FA change. */
    public static function renewSession(int $userId): void
    {
        session_regenerate_id(true);
        self::refreshPasswordSignature($userId);
        if (!empty($_SESSION['auth_remember'])) {
            self::persistCookie();
        }
    }

    /** Ask for the current password again before a sensitive change (throttled). Returns an error or null. */
    public static function confirmPassword(int $userId, string $password): ?string
    {
        if (throttle_count('confirm-password', (string) $userId, self::LOCK_WINDOW) >= 5) {
            return 'Too many wrong passwords. Please try again in 15 minutes.';
        }
        $hash = (string) Database::value('SELECT password_hash FROM users WHERE id = ?', [$userId]);
        if ($hash === '' || !password_verify($password, $hash)) {
            throttle_hit('confirm-password', (string) $userId);
            return 'Your current password is incorrect.';
        }
        return null;
    }

    /** Seconds until the current IP may try again (0 = not locked). */
    public static function lockoutRemaining(): int
    {
        $oldest = Database::value(
            'SELECT MIN(attempted_at) FROM (
                 SELECT attempted_at FROM login_attempts
                  WHERE ip_address = ? AND success = 0
                    AND attempted_at > (UTC_TIMESTAMP() - INTERVAL ? SECOND)
                  ORDER BY attempted_at DESC LIMIT ?
             ) t',
            [ip_bucket(), self::LOCK_WINDOW, self::MAX_IP_FAILURES]
        );
        if ($oldest === null) {
            return 0;
        }
        $unlockAt = strtotime($oldest . ' UTC') + self::LOCK_WINDOW;
        return max(0, $unlockAt - time());
    }

    // -----------------------------------------------------------------

    /** Binds the session to this installation's key. */
    private static function fingerprint(): string
    {
        // Not tied to the User-Agent: requests that pass through the service worker, browser
        // updates and "Request desktop site" change it and would sign app users out at random.
        return hash('sha256', 'session|' . config('app_key', ''));
    }
}
