-- =====================================================================
--  Self-hosted Scheduler — Database Schema
--  Target: MySQL 5.7+ / 8.x  or  MariaDB 10.3+   (InnoDB, utf8mb4)
--
--  Conventions
--  - Every booking timestamp is stored in UTC (DATETIME, no implicit
--    conversion). The PHP layer sets the session time_zone to '+00:00'.
--  - Availability rules and date overrides are "wall-clock" times in the
--    host's timezone (settings.timezone). PHP converts them to UTC per
--    date, so daylight-saving changes are handled correctly.
--  - No admin user is seeded here: install.php creates it with
--    password_hash(), so no known default password ever exists.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `user_recovery_codes`;
DROP TABLE IF EXISTS `user_settings`;
DROP TABLE IF EXISTS `sent_reminders`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `external_events`;
DROP TABLE IF EXISTS `booking_sync`;
DROP TABLE IF EXISTS `external_calendars`;
DROP TABLE IF EXISTS `calendar_accounts`;
DROP TABLE IF EXISTS `bookings`;
DROP TABLE IF EXISTS `event_availability_rules`;
DROP TABLE IF EXISTS `blocked_dates`;
DROP TABLE IF EXISTS `availability_rules`;
DROP TABLE IF EXISTS `event_types`;
DROP TABLE IF EXISTS `login_attempts`;
DROP TABLE IF EXISTS `rate_limits`;
DROP TABLE IF EXISTS `settings`;
DROP TABLE IF EXISTS `users`;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- users: admin accounts (built for one admin, ready for more)
-- ---------------------------------------------------------------------
CREATE TABLE `users` (
  `id`             INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `name`           VARCHAR(100)    NOT NULL,
  `email`          VARCHAR(190)    NOT NULL,
  `password_hash`  VARCHAR(255)    NOT NULL,          -- password_hash() output (bcrypt/argon2)
  `role`           ENUM('admin','staff') NOT NULL DEFAULT 'staff',  -- admin = Super Admin
  `username`       VARCHAR(60)         NULL,          -- public host page /u/{username}
  `job_title`      VARCHAR(120)        NULL,
  `bio`            TEXT                NULL,
  `avatar_path`    VARCHAR(255)        NULL,          -- relative to /uploads
  `timezone`       VARCHAR(64)         NULL,          -- NULL = site default timezone
  `feed_token_hash` CHAR(64)           NULL,          -- sha256 of personal iCal feed token
  `feed_token_enc` TEXT                NULL,          -- encrypted copy (shown in Profile)
  `totp_secret_enc` VARCHAR(255)       NULL,          -- 2FA secret, AES-256-GCM encrypted
  `totp_enabled_at` DATETIME           NULL,          -- NULL = 2FA off
  `totp_last_step` BIGINT UNSIGNED     NULL,          -- last used 30-second step (codes work once)
  `is_active`      TINYINT(1)      NOT NULL DEFAULT 1,
  `last_login_at`  DATETIME            NULL,
  `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_feed` (`feed_token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- event_types: "15-min call", "30-min consultation", ...
-- ---------------------------------------------------------------------
CREATE TABLE `event_types` (
  `id`                    INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  `user_id`               INT UNSIGNED      NOT NULL,
  `title`                 VARCHAR(150)      NOT NULL,
  `slug`                  VARCHAR(80)       NOT NULL,          -- a-z, 0-9, hyphens (validated in PHP)
  `description`           TEXT                  NULL,
  `location`              VARCHAR(255)          NULL,          -- "Google Meet", phone, address...
  `color`                 CHAR(7)           NOT NULL DEFAULT '#4F46E5',
  `duration_minutes`      SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  `buffer_before_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `buffer_after_minutes`  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `slot_interval_minutes` SMALLINT UNSIGNED     NULL,          -- NULL = use duration_minutes
  `min_notice_minutes`    INT UNSIGNED      NOT NULL DEFAULT 240,   -- no bookings sooner than 4 h out
  `max_days_ahead`        SMALLINT UNSIGNED NOT NULL DEFAULT 60,    -- booking window
  `requires_confirmation` TINYINT(1)        NOT NULL DEFAULT 0,     -- 1 = new bookings start as 'pending'
  `availability_mode`     ENUM('default','custom') NOT NULL DEFAULT 'default', -- custom = event_availability_rules
  `questions`             TEXT                  NULL,          -- JSON intake questions
  `auto_meet`             TINYINT(1)        NOT NULL DEFAULT 0,     -- video link: 0 none, 1 Google Meet, 2 Microsoft Teams
  `is_active`             TINYINT(1)        NOT NULL DEFAULT 1,
  `sort_order`            SMALLINT          NOT NULL DEFAULT 0,
  `created_at`            DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`            DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_event_types_slug` (`slug`),
  KEY `idx_event_types_user_active` (`user_id`, `is_active`, `sort_order`),
  CONSTRAINT `fk_event_types_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `chk_event_duration` CHECK (`duration_minutes` BETWEEN 5 AND 720)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- availability_rules: recurring weekly hours (host's local time)
-- Several rows per day are allowed, e.g. 09:00-12:00 and 13:00-17:00.
-- day_of_week follows PHP date('w'): 0 = Sunday ... 6 = Saturday
-- ---------------------------------------------------------------------
CREATE TABLE `availability_rules` (
  `id`           INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `user_id`      INT UNSIGNED     NOT NULL,
  `day_of_week`  TINYINT UNSIGNED NOT NULL,
  `start_time`   TIME             NOT NULL,
  `end_time`     TIME             NOT NULL,
  `created_at`   DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_avail_user_day` (`user_id`, `day_of_week`, `start_time`),
  CONSTRAINT `fk_avail_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `chk_avail_dow`   CHECK (`day_of_week` BETWEEN 0 AND 6),
  CONSTRAINT `chk_avail_range` CHECK (`end_time` > `start_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- event_availability_rules: weekly hours for ONE event type
-- (used when event_types.availability_mode = 'custom')
-- ---------------------------------------------------------------------
CREATE TABLE `event_availability_rules` (
  `id`             INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `event_type_id`  INT UNSIGNED     NOT NULL,
  `day_of_week`    TINYINT UNSIGNED NOT NULL,
  `start_time`     TIME             NOT NULL,
  `end_time`       TIME             NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_evavail_event_day` (`event_type_id`, `day_of_week`, `start_time`),
  CONSTRAINT `fk_evavail_event`
    FOREIGN KEY (`event_type_id`) REFERENCES `event_types` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `chk_evavail_dow`   CHECK (`day_of_week` BETWEEN 0 AND 6),
  CONSTRAINT `chk_evavail_range` CHECK (`end_time` > `start_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- blocked_dates: date overrides (host's local date/time)
--   type = 'blocked', times NULL      -> whole day off (vacation)
--   type = 'blocked', times set       -> busy window on that day
--   type = 'custom',  times set       -> replaces the weekly hours for
--                                        that date (several rows allowed)
-- ---------------------------------------------------------------------
CREATE TABLE `blocked_dates` (
  `id`           INT UNSIGNED                 NOT NULL AUTO_INCREMENT,
  `user_id`      INT UNSIGNED                 NOT NULL,
  `date`         DATE                         NOT NULL,
  `type`         ENUM('blocked','custom')     NOT NULL DEFAULT 'blocked',
  `start_time`   TIME                             NULL,
  `end_time`     TIME                             NULL,
  `reason`       VARCHAR(255)                     NULL,
  `created_at`   DATETIME                     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_blocked_user_date` (`user_id`, `date`),
  CONSTRAINT `fk_blocked_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `chk_blocked_times` CHECK (
        (`start_time` IS NULL AND `end_time` IS NULL AND `type` = 'blocked')
     OR (`start_time` IS NOT NULL AND `end_time` IS NOT NULL AND `end_time` > `start_time`)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- bookings
--   start_utc / end_utc             = the meeting itself
--   block_start_utc / block_end_utc = meeting + buffers, frozen at booking
--                                     time; used for every conflict check
--   active_slot                     = generated column, non-NULL only for
--                                     live bookings; the UNIQUE key on it is
--                                     a database-level safety net against
--                                     two live bookings at the same start.
-- ---------------------------------------------------------------------
CREATE TABLE `bookings` (
  `id`                   INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `uid`                  CHAR(32)      NOT NULL,     -- bin2hex(random_bytes(16)); public reference
  `ics_uid`              CHAR(32)      NOT NULL,     -- calendar UID; kept across reschedules so invites update in place
  `manage_token_hash`    CHAR(64)      NOT NULL,     -- sha256 of the client's cancel/reschedule token
  `user_id`              INT UNSIGNED  NOT NULL,     -- host
  `event_type_id`        INT UNSIGNED      NULL,     -- NULL if the event type is later deleted
  `event_title`          VARCHAR(150)  NOT NULL,     -- snapshot, keeps history readable
  `duration_minutes`     SMALLINT UNSIGNED NOT NULL, -- snapshot

  `start_utc`            DATETIME      NOT NULL,
  `end_utc`              DATETIME      NOT NULL,
  `block_start_utc`      DATETIME      NOT NULL,
  `block_end_utc`        DATETIME      NOT NULL,

  `client_name`          VARCHAR(120)  NOT NULL,
  `client_email`         VARCHAR(190)  NOT NULL,
  `client_phone`         VARCHAR(40)       NULL,
  `client_notes`         TEXT              NULL,
  `client_timezone`      VARCHAR(64)   NOT NULL DEFAULT 'UTC',   -- IANA name, e.g. Europe/Berlin
  `answers`              TEXT              NULL,     -- JSON [{"label":..,"answer":..}] intake answers
  `manage_token_enc`     TEXT              NULL,     -- encrypted manage token (for links in reminders)
  `meet_url`             VARCHAR(1000)     NULL,     -- Google Meet / Teams link created for this booking
  `reminder_24h_sent_at` DATETIME          NULL,
  `reminder_1h_sent_at`  DATETIME          NULL,

  `status`               ENUM('pending','confirmed','cancelled','rescheduled')
                                       NOT NULL DEFAULT 'confirmed',
  `cancelled_by`         ENUM('admin','client') NULL,
  `cancel_reason`        VARCHAR(500)      NULL,
  `rescheduled_from_id`  INT UNSIGNED      NULL,     -- points to the booking this one replaced
  `ics_sequence`         SMALLINT UNSIGNED NOT NULL DEFAULT 0,  -- iCalendar SEQUENCE, +1 on every change

  `ip_address`           VARBINARY(16)     NULL,     -- inet_pton(); for abuse tracing
  `created_at`           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  `active_slot`          DATETIME AS (
                            CASE WHEN `status` IN ('pending','confirmed')
                                 THEN `start_utc` ELSE NULL END
                          ) STORED,

  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bookings_uid`          (`uid`),
  UNIQUE KEY `uq_bookings_manage_token` (`manage_token_hash`),
  UNIQUE KEY `uq_bookings_active_slot`  (`user_id`, `active_slot`),   -- NULLs never collide
  KEY `idx_bookings_conflict`  (`user_id`, `block_start_utc`, `block_end_utc`, `status`),
  KEY `idx_bookings_status_start` (`status`, `start_utc`),
  KEY `idx_bookings_event_type`   (`event_type_id`),
  KEY `idx_bookings_client_email` (`client_email`),
  KEY `idx_bookings_ics_uid`      (`ics_uid`),
  KEY `idx_bookings_rescheduled`  (`rescheduled_from_id`),

  CONSTRAINT `fk_bookings_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_bookings_event_type`
    FOREIGN KEY (`event_type_id`) REFERENCES `event_types` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_bookings_rescheduled_from`
    FOREIGN KEY (`rescheduled_from_id`) REFERENCES `bookings` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `chk_bookings_times` CHECK (
        `end_utc` > `start_utc`
    AND `block_start_utc` <= `start_utc`
    AND `block_end_utc`   >= `end_utc`
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- calendar_accounts: two-way connections (Google, Microsoft, Apple CalDAV)
-- ---------------------------------------------------------------------
CREATE TABLE `calendar_accounts` (
  `id`                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `user_id`           INT UNSIGNED  NOT NULL,
  `method`            ENUM('google','caldav','microsoft') NOT NULL,
  `email_enc`         TEXT          NOT NULL,          -- encrypted account email
  `email_hash`        CHAR(64)      NOT NULL,          -- sha256, duplicate check
  `access_token_enc`  TEXT              NULL,          -- Google
  `refresh_token_enc` TEXT              NULL,          -- Google
  `token_expires_at`  DATETIME          NULL,          -- Google access token (UTC)
  `secret_enc`        TEXT              NULL,          -- Apple ID + app-specific password
  `home_url`          VARCHAR(500)      NULL,          -- CalDAV calendar home
  `push_calendar_id`  INT UNSIGNED      NULL,          -- external_calendars.id that receives bookings
  `status`            ENUM('connected','expired','error') NOT NULL DEFAULT 'connected',
  `last_error`        VARCHAR(500)      NULL,
  `last_checked_at`   DATETIME          NULL,
  `created_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_calacc_user_email` (`user_id`, `method`, `email_hash`),
  CONSTRAINT `fk_calacc_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- external_calendars: every calendar we read (feed, Google, iCloud, uploaded file)
-- ---------------------------------------------------------------------
CREATE TABLE `external_calendars` (
  `id`               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `user_id`          INT UNSIGNED  NOT NULL,
  `method`           ENUM('ics','google','caldav','upload','microsoft') NOT NULL DEFAULT 'ics',
  `account_id`       INT UNSIGNED      NULL,          -- calendar_accounts.id (google, caldav)
  `can_write`        TINYINT(1)    NOT NULL DEFAULT 0,
  `online_meetings`  TINYINT(1)    NOT NULL DEFAULT 0,    -- 1 = this Outlook calendar can create Teams meetings
  `label`            VARCHAR(100)  NOT NULL,
  `provider`         ENUM('google','microsoft','apple','other') NOT NULL DEFAULT 'other',
  `color`            CHAR(7)       NOT NULL DEFAULT '#64748B',
  `url_enc`          TEXT          NOT NULL,          -- encrypted feed URL / Google calendar id / CalDAV address
  `url_hash`         CHAR(64)      NOT NULL,          -- sha256 of normalized URL (duplicate check)
  `url_hint`         VARCHAR(120)  NOT NULL DEFAULT '',  -- masked, e.g. calendar.google.com/…a1b2c3
  `block_conflicts`  TINYINT(1)    NOT NULL DEFAULT 1,
  `show_on_calendar` TINYINT(1)    NOT NULL DEFAULT 1,
  `is_active`        TINYINT(1)    NOT NULL DEFAULT 1,
  `last_synced_at`   DATETIME          NULL,          -- last attempt (UTC)
  `last_success_at`  DATETIME          NULL,          -- last successful sync (UTC)
  `last_status`      ENUM('never','ok','error') NOT NULL DEFAULT 'never',
  `last_error`       VARCHAR(500)      NULL,
  `event_count`      INT UNSIGNED  NOT NULL DEFAULT 0,
  `created_at`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_extcal_user_url` (`user_id`, `url_hash`),
  KEY `idx_extcal_sync` (`is_active`, `last_synced_at`),
  CONSTRAINT `fk_extcal_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_extcal_account` FOREIGN KEY (`account_id`) REFERENCES `calendar_accounts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- booking_sync: bookings written to connected calendars (retry queue)
-- One row per account and calendar UID; the UID survives reschedules.
-- ---------------------------------------------------------------------
CREATE TABLE `booking_sync` (
  `id`              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `account_id`      INT UNSIGNED  NOT NULL,
  `calendar_id`     INT UNSIGNED      NULL,            -- where the event lives
  `user_id`         INT UNSIGNED  NOT NULL,
  `ics_uid`         CHAR(32)      NOT NULL,            -- bookings.ics_uid
  `remote_id`       VARCHAR(700)      NULL,            -- Google / Outlook event id, CalDAV address
  `status`          ENUM('pending','synced','deleted','failed') NOT NULL DEFAULT 'pending',
  `attempts`        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `next_attempt_at` DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_error`      VARCHAR(500)      NULL,
  `synced_at`       DATETIME          NULL,
  `created_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_booksync_account_uid` (`account_id`, `ics_uid`),
  KEY `idx_booksync_due` (`status`, `next_attempt_at`),
  KEY `idx_booksync_uid` (`ics_uid`),
  CONSTRAINT `fk_booksync_account`  FOREIGN KEY (`account_id`)  REFERENCES `calendar_accounts` (`id`)  ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_booksync_calendar` FOREIGN KEY (`calendar_id`) REFERENCES `external_calendars` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- external_events: cached, expanded instances from external_calendars
-- ---------------------------------------------------------------------
CREATE TABLE `external_events` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `calendar_id`  INT UNSIGNED    NOT NULL,
  `user_id`      INT UNSIGNED    NOT NULL,          -- denormalized for fast conflict checks
  `uid`          VARCHAR(255)    NOT NULL,
  `summary`      VARCHAR(255)    NOT NULL DEFAULT '',
  `location`     VARCHAR(255)    NOT NULL DEFAULT '',
  `start_utc`    DATETIME        NOT NULL,
  `end_utc`      DATETIME        NOT NULL,
  `all_day`      TINYINT(1)      NOT NULL DEFAULT 0,
  `is_busy`      TINYINT(1)      NOT NULL DEFAULT 1, -- TRANSP:TRANSPARENT ("free") = 0
  PRIMARY KEY (`id`),
  KEY `idx_extev_user_time` (`user_id`, `start_utc`, `end_utc`),
  KEY `idx_extev_calendar` (`calendar_id`),
  CONSTRAINT `fk_extev_calendar` FOREIGN KEY (`calendar_id`) REFERENCES `external_calendars` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- notifications: in-app bell (per recipient)
-- ---------------------------------------------------------------------
CREATE TABLE `notifications` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     INT UNSIGNED    NOT NULL,           -- recipient
  `type`        VARCHAR(30)     NOT NULL,           -- booking_created|booking_confirmed|booking_cancelled|booking_rescheduled|sync_error
  `title`       VARCHAR(200)    NOT NULL,
  `body`        VARCHAR(500)    NOT NULL DEFAULT '',
  `url`         VARCHAR(500)    NOT NULL DEFAULT '',
  `booking_id`  INT UNSIGNED        NULL,
  `is_read`     TINYINT(1)      NOT NULL DEFAULT 0,
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notif_user_unread` (`user_id`, `is_read`, `created_at`),
  CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- sent_reminders: one row per (booking, reminder offset) → never twice
-- ---------------------------------------------------------------------
CREATE TABLE `sent_reminders` (
  `booking_id`     INT UNSIGNED      NOT NULL,
  `offset_minutes` SMALLINT UNSIGNED NOT NULL,      -- e.g. 1440 = 24 h before
  `status`         ENUM('sent','skipped','failed') NOT NULL DEFAULT 'sent',
  `sent_at`        DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`booking_id`, `offset_minutes`),
  CONSTRAINT `fk_sentrem_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- user_settings: per-user key/value (alert preferences, personal push)
-- ---------------------------------------------------------------------
CREATE TABLE `user_settings` (
  `user_id`        INT UNSIGNED NOT NULL,
  `setting_key`    VARCHAR(64)  NOT NULL,
  `setting_value`  TEXT             NULL,
  `updated_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `setting_key`),
  CONSTRAINT `fk_usettings_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- user_recovery_codes: single-use 2FA backup codes (password_hash() only)
-- ---------------------------------------------------------------------
CREATE TABLE `user_recovery_codes` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     INT UNSIGNED NOT NULL,
  `code_hash`   VARCHAR(255) NOT NULL,
  `used_at`     DATETIME         NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_recovery_user` (`user_id`, `used_at`),
  CONSTRAINT `fk_recovery_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- settings: simple key/value store
-- ---------------------------------------------------------------------
CREATE TABLE `settings` (
  `setting_key`    VARCHAR(64)  NOT NULL,
  `setting_value`  TEXT             NULL,
  `updated_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- login_attempts: brute-force throttling for the admin login
-- ---------------------------------------------------------------------
CREATE TABLE `login_attempts` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip_address`    VARBINARY(16)   NOT NULL,
  `email`         VARCHAR(190)        NULL,
  `success`       TINYINT(1)      NOT NULL DEFAULT 0,
  `attempted_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_login_ip_time`    (`ip_address`, `attempted_at`),
  KEY `idx_login_email_time` (`email`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- rate_limits: generic per-IP hit counter (booking API, slot lookups...)
-- ---------------------------------------------------------------------
CREATE TABLE `rate_limits` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `bucket`      VARCHAR(40)     NOT NULL,          -- e.g. 'booking', 'slots'
  `ip_address`  VARBINARY(16)   NOT NULL,
  `hit_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rate_bucket_ip_time` (`bucket`, `ip_address`, `hit_at`),
  KEY `idx_rate_time` (`hit_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Default settings (install.php overwrites name/timezone/emails/token)
-- ---------------------------------------------------------------------
INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
  ('site_name',              'Book a Meeting'),
  ('admin_display_name',     'Admin'),
  ('timezone',               'America/Los_Angeles'),   -- host timezone (IANA name, DST-aware)
  ('time_format',            '12h'),                   -- '12h' or '24h'
  ('week_start',             '0'),                     -- 0 = Sunday, 1 = Monday
  -- Email
  ('mail_from_email',        'no-reply@example.com'),
  ('mail_from_name',         'Scheduler'),
  ('admin_notify_email',     ''),                      -- where new-booking alerts go
  ('organizer_email',        ''),                      -- ORGANIZER in .ics invites
  ('send_client_emails',     '1'),
  ('send_admin_emails',      '1'),
  ('mail_transport',         'smtp'),                  -- 'smtp' (recommended) or 'mail'
  ('mail_use_f_param',       '1'),                     -- pass -f<from> to mail() (envelope sender)
  ('smtp_host',              ''),
  ('smtp_port',              '587'),
  ('smtp_encryption',        'tls'),                   -- 'tls' (STARTTLS), 'ssl' (implicit), 'none'
  ('smtp_username',          ''),
  ('smtp_password_enc',      ''),                      -- AES-256-GCM, key derived from config app_key
  ('smtp_timeout',           '15'),
  ('smtp_verify_peer',       '1'),
  ('smtp_fallback_to_mail',  '1'),                     -- retry with mail() if SMTP fails
  -- Calendar feed
  ('ical_feed_token_hash',   ''),                      -- sha256 of the private feed token
  ('ical_feed_token_enc',    ''),                      -- encrypted copy so Settings can show the URL
  -- Abuse protection (booking API)
  ('booking_rate_limit',     '10'),                    -- max booking attempts per IP ...
  ('booking_rate_window',    '3600'),                  -- ... per this many seconds
  -- Branding
  ('brand_color',            '#4F46E5'),
  ('logo_path',              ''),
  ('pwa_short_name',         ''),                      -- '' = shortened site name (home-screen label)
  ('header_title',           ''),                      -- '' = host/site name
  ('header_subtitle',        ''),                      -- welcome message on the landing page
  -- Reminders (cron.php)
  ('cron_token_hash',        ''),
  ('cron_token_enc',         ''),
  -- v3: notifications & reminders
  ('reminder_offsets',       '1440,60'),               -- minutes before start, comma separated
  ('notify_client_created',  '1'),
  ('notify_client_confirmed','1'),
  ('notify_client_cancelled','1'),
  ('notify_client_rescheduled','1'),
  ('team_webhook_url_enc',   ''),
  ('team_telegram_token_enc',''),
  ('team_telegram_chat_id',  ''),
  ('team_push_events',       'created,cancelled,rescheduled'),
  ('sync_interval_minutes',  '15'),
  ('ms_client_id',           ''),
  ('ms_client_secret_enc',   ''),                      -- encrypted
  ('ms_tenant_id',           'common'),                -- work + personal accounts
  ('google_client_id',       ''),
  ('google_client_secret_enc', ''),                    -- encrypted
  ('embed_allowed',          '1'),                     -- allow <iframe> embedding of booking pages
  ('require_2fa_admins',     '0'),                     -- 1 = Super Admins must use 2FA
  ('schema_version',         '8');
