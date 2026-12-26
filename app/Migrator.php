<?php
declare(strict_types=1);

/**
 * Database upgrade to v3.3 (schema 8) from v1 (≤3), v2 (4), v3.0 (5), v3.1 (6) or v3.2 (7).
 * Idempotent and non-destructive: every step checks information_schema
 * first and only ADDS columns, indexes, tables, settings and rows.
 * Nothing is dropped or overwritten.
 *
 * New tables are created from their CREATE TABLE statements in
 * sql/schema.sql (single source of truth).
 *
 * Used by upgrade_v3.php. sql/migrate_v2.sql, migrate_v3.sql, migrate_v3_1.sql, migrate_v3_2.sql and migrate_2fa.sql contain
 * the same changes as plain SQL for phpMyAdmin users.
 */
final class Migrator
{
    public const TARGET_VERSION = 8;

    /** Tables added after v1, in foreign-key order. */
    private const NEW_TABLES = ['event_availability_rules', 'calendar_accounts', 'external_calendars', 'booking_sync', 'external_events', 'notifications', 'sent_reminders', 'user_settings', 'user_recovery_codes'];

    /** Column definitions to add: table => [column => definition]. */
    private const COLUMNS = [
        'users' => [
            'role'            => "ENUM('admin','staff') NOT NULL DEFAULT 'staff' AFTER `password_hash`",
            'username'        => 'VARCHAR(60) NULL AFTER `role`',
            'job_title'       => 'VARCHAR(120) NULL AFTER `username`',
            'bio'             => 'TEXT NULL AFTER `job_title`',
            'avatar_path'     => 'VARCHAR(255) NULL AFTER `bio`',
            'timezone'        => 'VARCHAR(64) NULL AFTER `avatar_path`',
            'feed_token_hash' => 'CHAR(64) NULL AFTER `timezone`',
            'feed_token_enc'  => 'TEXT NULL AFTER `feed_token_hash`',
            'totp_secret_enc' => 'VARCHAR(255) NULL AFTER `feed_token_enc`',
            'totp_enabled_at' => 'DATETIME NULL AFTER `totp_secret_enc`',
            'totp_last_step'  => 'BIGINT UNSIGNED NULL AFTER `totp_enabled_at`',
        ],
        'event_types' => [
            'availability_mode' => "ENUM('default','custom') NOT NULL DEFAULT 'default' AFTER `requires_confirmation`",
            'questions'         => 'TEXT NULL AFTER `availability_mode`',
            'auto_meet'         => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `questions`',
        ],
        'bookings' => [
            'answers'              => 'TEXT NULL AFTER `client_timezone`',
            'manage_token_enc'     => 'TEXT NULL AFTER `answers`',
            'reminder_24h_sent_at' => 'DATETIME NULL AFTER `manage_token_enc`',
            'reminder_1h_sent_at'  => 'DATETIME NULL AFTER `reminder_24h_sent_at`',
            'meet_url'             => 'VARCHAR(1000) NULL AFTER `manage_token_enc`',
        ],
        'external_calendars' => [
            'method'     => "ENUM('ics','google','caldav','upload','microsoft') NOT NULL DEFAULT 'ics' AFTER `user_id`",
            'account_id' => 'INT UNSIGNED NULL AFTER `method`',
            'can_write'  => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `account_id`',
            'online_meetings' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `can_write`',
        ],
    ];

    /** Columns to widen: [table, column, new definition, type text that shows it is already done]. */
    private const WIDEN = [
        ['calendar_accounts', 'method', "ENUM('google','caldav','microsoft') NOT NULL", 'microsoft'],
        ['external_calendars', 'method', "ENUM('ics','google','caldav','upload','microsoft') NOT NULL DEFAULT 'ics'", 'microsoft'],
        ['bookings', 'meet_url', 'VARCHAR(1000) NULL', '1000'],
    ];

    private const INDEXES = [
        ['users', 'uq_users_username', 'UNIQUE KEY `uq_users_username` (`username`)'],
        ['users', 'uq_users_feed', 'UNIQUE KEY `uq_users_feed` (`feed_token_hash`)'],
    ];

    private const SETTINGS = [
        'brand_color'     => '#4F46E5',
        'logo_path'       => '',
        'header_title'    => '',
        'header_subtitle' => '',
        'reminders_24h'   => '1',
        'reminders_1h'    => '1',
        'cron_token_hash' => '',
        'cron_token_enc'  => '',
        // v3
        'notify_client_created'     => '1',
        'notify_client_confirmed'   => '1',
        'notify_client_cancelled'   => '1',
        'notify_client_rescheduled' => '1',
        'team_webhook_url_enc'      => '',
        'team_telegram_token_enc'   => '',
        'team_telegram_chat_id'     => '',
        'team_push_events'          => 'created,cancelled,rescheduled',
        'sync_interval_minutes'     => '15',
        'embed_allowed'             => '1',
        'pwa_short_name'            => '',
        // v3.1
        'google_client_id'          => '',
        'google_client_secret_enc'  => '',
        // v3.2
        'ms_client_id'              => '',
        'ms_client_secret_enc'      => '',
        'ms_tenant_id'              => 'common',
        // v3.3
        'require_2fa_admins'        => '0',
    ];

    public const TABLES = ['users', 'event_types', 'availability_rules', 'blocked_dates', 'bookings', 'settings', 'login_attempts', 'rate_limits'];

    public function __construct(private PDO $db)
    {
    }

    /** Current schema_version from settings (1 if the key is missing). */
    public function currentVersion(): int
    {
        try {
            $v = $this->db->query("SELECT setting_value FROM settings WHERE setting_key = 'schema_version'")->fetchColumn();
            return $v === false ? 1 : (int) $v;
        } catch (Throwable) {
            return 0;
        }
    }

    /** Human-readable list of what still needs to be done. */
    public function pendingSteps(): array
    {
        $steps = [];
        foreach (self::COLUMNS as $table => $cols) {
            foreach ($cols as $col => $def) {
                if ($this->tableExists($table) && !$this->columnExists($table, $col)) {
                    $steps[] = "Add column {$table}.{$col}";
                }
            }
        }
        foreach (self::WIDEN as [$table, $col, , $mark]) {
            if ($this->tableExists($table) && $this->columnExists($table, $col) && !str_contains($this->columnType($table, $col), $mark)) {
                $steps[] = "Widen column {$table}.{$col}";
            }
        }
        foreach (self::NEW_TABLES as $t) {
            if (!$this->tableExists($t)) {
                $steps[] = "Create table {$t}";
            }
        }
        if (!$this->settingExists('reminder_offsets')) {
            $steps[] = 'Convert reminder settings to configurable intervals';
        }
        foreach (self::INDEXES as [$table, $name]) {
            if (!$this->indexExists($table, $name)) {
                $steps[] = "Add index {$table}.{$name}";
            }
        }
        foreach (self::SETTINGS as $k => $v) {
            if (!$this->settingExists($k)) {
                $steps[] = "Add setting {$k}";
            }
        }
        if ($this->currentVersion() < self::TARGET_VERSION) {
            if ($this->currentVersion() < 4) {
                $steps[] = 'Assign roles, usernames and personal calendar feeds to existing users';
            }
            $steps[] = 'Set schema_version = ' . self::TARGET_VERSION;
        }
        return $steps;
    }

    /** Missing v1 tables (upgrade cannot run without them). */
    public function missingBaseTables(): array
    {
        return array_values(array_filter(self::TABLES, fn ($t) => !$this->tableExists($t)));
    }

    /**
     * Apply every pending change. Returns a log of what was done.
     * DDL statements auto-commit in MySQL, which is why each step is
     * individually idempotent instead of relying on one transaction.
     */
    public function run(): array
    {
        $log = [];
        $wasV1 = $this->currentVersion() < self::TARGET_VERSION;
        $roleAdded = !$this->columnExists('users', 'role');

        $log = $this->createMissingTables();   // complete tables from schema.sql; existing ones get columns below

        foreach (self::COLUMNS as $table => $cols) {
            foreach ($cols as $col => $def) {
                if (!$this->columnExists($table, $col)) {
                    $this->db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}");
                    $log[] = "Added column {$table}.{$col}";
                }
            }
        }

        foreach (self::WIDEN as [$table, $col, $def, $mark]) {
            if (!str_contains($this->columnType($table, $col), $mark)) {
                $this->db->exec("ALTER TABLE `{$table}` MODIFY COLUMN `{$col}` {$def}");
                $log[] = "Widened column {$table}.{$col}";
            }
        }

        if (!$this->value("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'external_calendars' AND CONSTRAINT_NAME = 'fk_extcal_account'")) {
            $this->db->exec('ALTER TABLE external_calendars ADD CONSTRAINT `fk_extcal_account` FOREIGN KEY (`account_id`) REFERENCES `calendar_accounts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE');
            $log[] = 'Linked external_calendars to calendar_accounts';
        }

        // ---- data: roles, usernames, feeds (before unique indexes) ----
        $fromV1 = $this->currentVersion() < 4;
        if ($roleAdded || ($wasV1 && $fromV1)) {
            // In v1 every account had full access, so existing users become Super Admins.
            $n = $this->db->exec("UPDATE users SET role = 'admin'");
            $log[] = "Set role = admin for {$n} existing user(s)";
        }
        $log = array_merge($log, $this->backfillUsernames());
        $log = array_merge($log, $this->moveGlobalFeedToFirstUser());

        foreach (self::INDEXES as [$table, $name, $def]) {
            if (!$this->indexExists($table, $name)) {
                $this->db->exec("ALTER TABLE `{$table}` ADD {$def}");
                $log[] = "Added index {$table}.{$name}";
            }
        }

        $log = array_merge($log, $this->migrateReminders());

        $ins = $this->db->prepare('INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?)');
        foreach (self::SETTINGS as $k => $v) {
            if (!$this->settingExists($k)) {
                $ins->execute([$k, $v]);
                $log[] = "Added setting {$k}";
            }
        }

        $this->db->prepare(
            "INSERT INTO settings (setting_key, setting_value) VALUES ('schema_version', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        )->execute([(string) self::TARGET_VERSION]);
        $log[] = 'schema_version = ' . self::TARGET_VERSION;

        return $log;
    }

    /**
     * Write a full SQL dump of the scheduler tables (structure + data)
     * to $file. Plain PHP, so it works without mysqldump/shell access.
     */
    public function backupTo(string $file): array
    {
        $fh = fopen($file, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Cannot write backup file.');
        }
        $stats = [];
        fwrite($fh, "-- Scheduler backup " . gmdate('Y-m-d H:i:s') . " UTC (schema " . $this->currentVersion() . ", before upgrade)\n");
        fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET time_zone = '+00:00';\n\n");

        foreach (array_merge(self::TABLES, self::NEW_TABLES) as $table) {
            if (!$this->tableExists($table)) {
                continue;
            }
            $create = $this->db->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
            fwrite($fh, "DROP TABLE IF EXISTS `{$table}`;\n{$create};\n\n");

            // Generated columns cannot be inserted; skip them.
            $cols = $this->db->prepare(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND (EXTRA NOT LIKE '%GENERATED%' AND EXTRA NOT LIKE '%PERSISTENT%' AND EXTRA NOT LIKE '%VIRTUAL%')
                  ORDER BY ORDINAL_POSITION"
            );
            $cols->execute([$table]);
            $names = $cols->fetchAll(PDO::FETCH_COLUMN);
            $list  = '`' . implode('`, `', $names) . '`';

            $rows = $this->db->query("SELECT {$list} FROM `{$table}`");
            $count = 0;
            while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                $vals = array_map(fn ($v) => $v === null ? 'NULL' : $this->db->quote((string) $v), $row);
                fwrite($fh, "INSERT INTO `{$table}` ({$list}) VALUES (" . implode(', ', $vals) . ");\n");
                $count++;
            }
            fwrite($fh, "\n");
            $stats[$table] = $count;
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS = 1;\n");
        fclose($fh);
        @chmod($file, 0600);
        return $stats;
    }

    // -----------------------------------------------------------------

    /** Create any NEW_TABLES that are missing, using sql/schema.sql. */
    private function createMissingTables(): array
    {
        $missing = array_values(array_filter(self::NEW_TABLES, fn ($t) => !$this->tableExists($t)));
        if (!$missing) {
            return [];
        }
        $schema = (string) @file_get_contents(dirname(__DIR__) . '/sql/schema.sql');
        if ($schema === '') {
            throw new RuntimeException('sql/schema.sql is missing. Upload the complete sql/ folder.');
        }
        $lines = array_filter(explode("\n", str_replace("\r\n", "\n", $schema)), static fn ($l) => !str_starts_with(ltrim($l), '--'));
        $clean = preg_replace('/\s--\s.*$/m', '', implode("\n", $lines));
        $log = [];
        foreach (preg_split('/;\s*(\n|$)/', (string) $clean) as $stmt) {
            if (preg_match('/^\s*CREATE TABLE `([a-z_]+)`/i', $stmt, $m) && in_array($m[1], $missing, true)) {
                $this->db->exec(trim($stmt));
                $log[] = "Created table {$m[1]}";
            }
        }
        foreach ($missing as $t) {
            if (!$this->tableExists($t)) {
                throw new RuntimeException("Could not create table {$t} (definition not found in sql/schema.sql).");
            }
        }
        return $log;
    }

    /** v2 had fixed 24h/1h reminders; v3 uses a list of offsets + a tracking table. */
    private function migrateReminders(): array
    {
        $log = [];
        if (!$this->settingExists('reminder_offsets')) {
            $r24 = $this->value("SELECT setting_value FROM settings WHERE setting_key = 'reminders_24h'");
            $r1  = $this->value("SELECT setting_value FROM settings WHERE setting_key = 'reminders_1h'");
            $offsets = [];
            if ($r24 !== '0') {
                $offsets[] = 1440;
            }
            if ($r1 !== '0') {
                $offsets[] = 60;
            }
            $this->db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('reminder_offsets', ?)")->execute([implode(',', $offsets)]);
            $log[] = 'Reminder intervals: ' . ($offsets ? implode(', ', array_map(fn ($o) => ($o / 60) . 'h', $offsets)) : 'off');
        }
        // Remember reminders v2 already sent, so nobody gets a duplicate.
        if ($this->columnExists('bookings', 'reminder_24h_sent_at')) {
            $n  = $this->db->exec("INSERT IGNORE INTO sent_reminders (booking_id, offset_minutes, status, sent_at)
                                   SELECT id, 1440, 'sent', reminder_24h_sent_at FROM bookings WHERE reminder_24h_sent_at IS NOT NULL");
            $n += $this->db->exec("INSERT IGNORE INTO sent_reminders (booking_id, offset_minutes, status, sent_at)
                                   SELECT id, 60, 'sent', reminder_1h_sent_at FROM bookings WHERE reminder_1h_sent_at IS NOT NULL");
            if ($n) {
                $log[] = "Carried over {$n} already-sent reminder(s)";
            }
        }
        return $log;
    }

    private function backfillUsernames(): array
    {
        $log  = [];
        $rows = $this->db->query("SELECT id, name, email FROM users WHERE username IS NULL OR username = '' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $base = self::slugify((string) $r['name']) ?: self::slugify((string) strstr((string) $r['email'], '@', true)) ?: 'user';
            $base = substr($base, 0, 50);
            $name = $base;
            for ($i = 2; $this->value('SELECT id FROM users WHERE username = ? AND id <> ?', [$name, $r['id']]); $i++) {
                $name = $base . '-' . $i;
            }
            $this->db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute([$name, $r['id']]);
            $log[] = "Username for user #{$r['id']}: {$name}";
        }
        return $log;
    }

    /** Keep the v1 feed URL working by giving its token to the first admin. */
    private function moveGlobalFeedToFirstUser(): array
    {
        $hash = $this->value("SELECT setting_value FROM settings WHERE setting_key = 'ical_feed_token_hash'");
        if (!$hash) {
            return [];
        }
        $enc   = $this->value("SELECT setting_value FROM settings WHERE setting_key = 'ical_feed_token_enc'");
        $first = $this->value("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1");
        if (!$first || $this->value('SELECT id FROM users WHERE feed_token_hash = ?', [$hash])) {
            return [];
        }
        $this->db->prepare('UPDATE users SET feed_token_hash = ?, feed_token_enc = ? WHERE id = ? AND feed_token_hash IS NULL')
            ->execute([$hash, $enc ?: null, $first]);
        return ["Your existing calendar feed URL now belongs to user #{$first} (it keeps working)"];
    }

    public static function slugify(string $s): string
    {
        $s = strtolower(trim($s));
        if (function_exists('iconv')) {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($t !== false) {
                $s = strtolower($t);
            }
        }
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    }

    private function value(string $sql, array $params = []): mixed
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->value('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
    }

    private function columnExists(string $table, string $col): bool
    {
        return (bool) $this->value('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $col]);
    }

    private function columnType(string $table, string $col): string
    {
        return (string) $this->value('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $col]);
    }

    private function indexExists(string $table, string $name): bool
    {
        return (bool) $this->value('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $name]);
    }

    private function settingExists(string $key): bool
    {
        return (bool) $this->value('SELECT 1 FROM settings WHERE setting_key = ?', [$key]);
    }
}
