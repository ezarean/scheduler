<?php
declare(strict_types=1);

/**
 * Two-factor authentication for user accounts.
 *
 *  - The TOTP secret is stored encrypted (users.totp_secret_enc, AES-256-GCM)
 *  - 8 single-use recovery codes, stored with password_hash()
 *  - A code works once: the last used time step is remembered
 *  - Wrong codes are limited per account and per network
 */
final class TwoFactor
{
    public const RECOVERY_CODES = 8;
    /** Without look-alikes (0/O, 1/I/L). 10 characters ≈ 49 bits. */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    private const MAX_PER_15_MIN = 5;
    private const MAX_PER_DAY    = 20;
    private const MAX_PER_IP     = 10;

    public static function isEnabled(?array $user): bool
    {
        return !empty($user['totp_enabled_at']);
    }

    /**
     * Check an app code or a recovery code for this user. Returns 'ok', 'invalid' or 'locked'.
     * Each try is recorded before it is checked, so parallel guesses count too.
     */
    public static function verify(array $user, string $code): string
    {
        $userId = (int) $user['id'];
        $tries  = [self::recordTry('2fa', throttle_key('user-' . $userId)), self::recordTry('2fa-ip', ip_bucket())];
        $recent = self::countTries($tries[0], 900);
        if ($recent > self::MAX_PER_15_MIN || self::countTries($tries[0], 86400) > self::MAX_PER_DAY || self::countTries($tries[1], 900) > self::MAX_PER_IP) {
            self::forgetTries($tries);
            return 'locked';
        }

        $code = strtoupper((string) preg_replace('/[\s-]+/', '', $code));
        $ok   = preg_match('/^\d{6}$/', $code) ? self::useTotp($user, $code) : self::useRecoveryCode($userId, $code);
        if ($ok) {
            self::forgetTries($tries);
            return 'ok';
        }

        log_message('security', "Wrong 2FA code for user #{$userId} from " . client_ip());
        if ($recent === self::MAX_PER_15_MIN) {
            Inbox::add($userId, 'security', 'Sign-in blocked: wrong 2FA codes', 'Someone entered your correct password but ' . self::MAX_PER_15_MIN . ' wrong codes. If it was not you, change your password now.', url('admin/profile.php') . '#account');
            return 'locked';
        }
        return 'invalid';
    }

    /** Turn 2FA on with a secret the user has just proven to have. Returns the recovery codes (shown once). */
    public static function enable(int $userId, string $secret, int $usedStep): array
    {
        $codes = Database::transaction(static function () use ($userId, $secret, $usedStep): array {
            Database::update('users', [
                'totp_secret_enc' => encrypt_secret($secret), 'totp_enabled_at' => gmdate('Y-m-d H:i:s'), 'totp_last_step' => $usedStep,
            ], 'id = :id', ['id' => $userId]);
            return self::newRecoveryCodes($userId);
        });
        self::notify($userId, 'Two-factor authentication is on', 'Two-factor authentication was turned on for your account. From now on you need a code from your authenticator app to sign in.');
        return $codes;
    }

    /** Turn 2FA off and delete the secret and all recovery codes. */
    public static function disable(int $userId, bool $byAdmin = false): void
    {
        Database::transaction(static function () use ($userId): void {
            Database::execute('UPDATE users SET totp_secret_enc = NULL, totp_enabled_at = NULL, totp_last_step = NULL WHERE id = ?', [$userId]);
            Database::execute('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
        });
        log_message('security', "2FA turned off for user #{$userId}" . ($byAdmin ? ' by Super Admin #' . Auth::id() : ''));
        self::notify($userId, 'Two-factor authentication is off', 'Two-factor authentication was turned off for your account' . ($byAdmin ? ' by a Super Admin' : '') . '. If you did not expect this, change your password and set it up again.');
    }

    /** Replace all recovery codes. Returns the new ones (shown once). */
    public static function regenerateRecoveryCodes(int $userId): array
    {
        return Database::transaction(static fn (): array => self::newRecoveryCodes($userId));
    }

    public static function recoveryCodesLeft(int $userId): int
    {
        return (int) Database::value('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }

    // -----------------------------------------------------------------

    private static function newRecoveryCodes(int $userId): array
    {
        Database::execute('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $code = '';
            for ($c = 0; $c < 10; $c++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            Database::insert('user_recovery_codes', ['user_id' => $userId, 'code_hash' => password_hash($code, PASSWORD_BCRYPT, ['cost' => 10])]);
            $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
        }
        return $codes;
    }

    private static function useTotp(array $user, string $code): bool
    {
        $step = TotpService::verify(decrypt_secret($user['totp_secret_enc'] ?? null), $code);
        // The UPDATE decides: of two requests with the same code, only one can move the step forward.
        return $step !== null && Database::execute(
            'UPDATE users SET totp_last_step = ? WHERE id = ? AND totp_enabled_at IS NOT NULL AND (totp_last_step IS NULL OR totp_last_step < ?)',
            [$step, (int) $user['id'], $step]
        ) === 1;
    }

    private static function useRecoveryCode(int $userId, string $code): bool
    {
        if (!preg_match('/^[' . self::CODE_ALPHABET . ']{10}$/', $code)) {
            return false;
        }
        foreach (Database::fetchAll('SELECT id, code_hash FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$userId]) as $row) {
            if (password_verify($code, $row['code_hash'])
                && Database::execute('UPDATE user_recovery_codes SET used_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL', [(int) $row['id']]) === 1) {
                $left = self::recoveryCodesLeft($userId);
                self::notify($userId, 'A recovery code was used', "One of your recovery codes was used to sign in or to change your security settings. You have {$left} left." . ($left < 3 ? ' Create new ones under Security in the admin panel.' : ''));
                return true;
            }
        }
        return false;
    }

    private static function recordTry(string $bucket, string $key): array
    {
        return ['id' => Database::insert('rate_limits', ['bucket' => $bucket, 'ip_address' => $key]), 'bucket' => $bucket, 'key' => $key];
    }

    private static function countTries(array $try, int $seconds): int
    {
        return (int) Database::value(
            'SELECT COUNT(*) FROM rate_limits WHERE bucket = ? AND ip_address = ? AND id <= ? AND hit_at > (UTC_TIMESTAMP() - INTERVAL ? SECOND)',
            [$try['bucket'], $try['key'], $try['id'], $seconds]
        );
    }

    private static function forgetTries(array $tries): void
    {
        foreach ($tries as $t) {
            Database::execute('DELETE FROM rate_limits WHERE id = ?', [$t['id']]);
        }
    }

    /** Email + bell. Failures never block the change itself. */
    private static function notify(int $userId, string $title, string $text): void
    {
        Inbox::add($userId, 'security', $title, $text, url('admin/security.php'));
        try {
            $user = Database::fetch('SELECT name, email FROM users WHERE id = ?', [$userId]);
            Mailer::fromSettings()->send([
                'to' => $user, 'subject' => $title . ' · ' . setting('site_name', 'Scheduler'),
                'html' => Mailer::layout($title, '<p>' . e($text) . '</p>', ['label' => 'Open security settings', 'url' => url('admin/security.php')]),
            ]);
        } catch (Throwable $e) {
            log_message('mail', 'Security notice failed: ' . $e->getMessage());
        }
    }
}
