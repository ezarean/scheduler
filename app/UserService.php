<?php
declare(strict_types=1);

/** Shared user logic for admin/profile.php and admin/users.php. */
final class UserService
{
    /**
     * Validate profile/account fields.
     * @param bool $withRole include role + is_active (Super Admin editing someone)
     * @return array{0: array, 1: array<string,string>} [data, errors]
     */
    public static function validate(array $in, ?int $id, bool $withRole = false): array
    {
        $e = [];
        $d = [];
        $d['name'] = clean_line((string) ($in['name'] ?? ''), 100);
        if (mb_strlen($d['name']) < 2) {
            $e['name'] = 'Enter a name.';
        }

        $email = valid_email((string) ($in['email'] ?? ''));
        if ($email === null) {
            $e['email'] = 'Enter a valid email address.';
        } elseif (Database::value('SELECT id FROM users WHERE email = ? AND id <> ?', [$email, $id ?? 0])) {
            $e['email'] = 'Another account already uses this email.';
        }
        $d['email'] = $email ?? '';

        $username = strtolower(trim((string) ($in['username'] ?? '')));
        if (!valid_username($username)) {
            $e['username'] = 'Use 3–60 lowercase letters, numbers or hyphens (e.g. jane-doe).';
        } elseif (Database::value('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, $id ?? 0])) {
            $e['username'] = 'This username is taken.';
        }
        $d['username'] = $username;

        $d['job_title'] = clean_line((string) ($in['job_title'] ?? ''), 120) ?: null;
        $bio = trim(str_replace("\r\n", "\n", (string) ($in['bio'] ?? '')));
        $d['bio'] = $bio !== '' ? mb_substr($bio, 0, 2000) : null;

        $tz = (string) ($in['timezone'] ?? '');
        if ($tz !== '' && !valid_timezone($tz)) {
            $e['timezone'] = 'Choose a valid timezone.';
        }
        $d['timezone'] = $tz !== '' ? $tz : null;

        if ($withRole) {
            $d['role']      = ($in['role'] ?? '') === 'admin' ? 'admin' : 'staff';
            $d['is_active'] = !empty($in['is_active']) ? 1 : 0;
        }
        return [$d, $e];
    }

    /** New personal feed token: stores hash + encrypted copy, returns the token. */
    public static function regenerateFeed(int $userId): string
    {
        $token = random_token(32);
        // On sites that started on v1, this user's link may also be the old site-wide
        // feed token. Retire that copy too, or the "stopped" URL would keep working.
        $old    = (string) Database::value('SELECT feed_token_hash FROM users WHERE id = ?', [$userId]);
        $legacy = (string) setting('ical_feed_token_hash', '');
        if ($legacy !== '' && $old !== '' && hash_equals($legacy, $old)) {
            setting_set('ical_feed_token_hash', '');
            setting_set('ical_feed_token_enc', '');
        }
        Database::update('users', ['feed_token_hash' => token_hash($token), 'feed_token_enc' => encrypt_secret($token)], 'id = :id', ['id' => $userId]);
        return $token;
    }

    /** Current feed URL for a user (null if none yet). */
    public static function feedUrl(array $user): ?string
    {
        $t = decrypt_secret($user['feed_token_enc'] ?? null);
        return $t !== '' ? feed_url($t) : null;
    }

    /** Readable random password, e.g. "Kite-7342-Moss-plum". */
    public static function generatePassword(): string
    {
        $words = ['Amber', 'Brook', 'Cedar', 'Delta', 'Ember', 'Fable', 'Grove', 'Harbor', 'Iris', 'Juniper', 'Kite', 'Lumen', 'Maple', 'Nova', 'Orbit', 'Pine', 'Quartz', 'Ridge', 'Sage', 'Tide', 'Umber', 'Vale', 'Willow', 'Zephyr'];
        return $words[random_int(0, count($words) - 1)] . '-' . random_int(1000, 9999) . '-' . $words[random_int(0, count($words) - 1)] . '-' . strtolower($words[random_int(0, count($words) - 1)]);
    }

    /** Suggest a free username from a name. */
    public static function suggestUsername(string $name): string
    {
        $base = substr(Migrator::slugify($name) ?: 'user', 0, 50);
        if (strlen($base) < 3) {
            $base .= '-user';
        }
        $u = $base;
        for ($i = 2; Database::value('SELECT id FROM users WHERE username = ?', [$u]) || !valid_username($u); $i++) {
            $u = $base . '-' . $i;
        }
        return $u;
    }

    public static function activeAdminCount(): int
    {
        return (int) Database::value("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1");
    }
}
