<?php
declare(strict_types=1);

/** Per-user preferences (user_settings table), cached per request. */
final class Prefs
{
    /** Defaults for host alert preferences. */
    public const DEFAULTS = [
        'alert_email_created'     => '1',
        'alert_email_confirmed'   => '1',
        'alert_email_cancelled'   => '1',
        'alert_email_rescheduled' => '1',
        'push_created'            => '1',
        'push_confirmed'          => '0',
        'push_cancelled'          => '1',
        'push_rescheduled'        => '1',
        'telegram_token_enc'      => '',
        'telegram_chat_id'        => '',
        'webhook_url_enc'         => '',
    ];

    private static array $cache = [];

    public static function all(int $userId): array
    {
        if (!isset(self::$cache[$userId])) {
            $rows = [];
            foreach (Database::fetchAll('SELECT setting_key, setting_value FROM user_settings WHERE user_id = ?', [$userId]) as $r) {
                $rows[$r['setting_key']] = (string) $r['setting_value'];
            }
            self::$cache[$userId] = $rows + self::DEFAULTS;
        }
        return self::$cache[$userId];
    }

    public static function get(int $userId, string $key, ?string $default = null): ?string
    {
        $v = self::all($userId)[$key] ?? null;
        return $v === null || $v === '' ? $default : $v;
    }

    public static function bool(int $userId, string $key): bool
    {
        return (self::all($userId)[$key] ?? '0') === '1';
    }

    public static function set(int $userId, string $key, string|bool|null $value): void
    {
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        }
        Database::execute(
            'INSERT INTO user_settings (user_id, setting_key, setting_value) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [$userId, $key, $value]
        );
        unset(self::$cache[$userId]);
    }
}
