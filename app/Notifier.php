<?php
declare(strict_types=1);

/**
 * Booking notifications (v3).
 *
 * For every booking event (created, confirmed, cancelled, rescheduled):
 *  - client email: on/off per event (Notifications → Client emails), editable
 *    subject + intro templates, iTIP invite (.ics REQUEST/CANCEL) and
 *    one-click "Add to calendar" buttons
 *  - host email:   per-host preference (My alerts) + optional team copy
 *  - in-app bell:  host + Super Admins
 *  - push:         host's and team's Telegram / webhook targets
 *
 * Reminders are sent by cron.php through reminder(). A failed email or
 * push never breaks a booking; errors are logged.
 */
final class Notifier
{
    public static function bookingCreated(array $b, string $token): void
    {
        $manage  = manage_url($token);
        $pending = $b['status'] === 'pending';

        if (self::clientOn('created')) {
            $type = $pending ? 'pending' : 'created';
            $vars = Templates::vars($b, $manage);
            self::send(
                self::client($b),
                Templates::subject($type, $vars),
                Mailer::layout(
                    $pending ? 'Booking request received' : 'Your meeting is booked',
                    Templates::introHtml($type, $vars) . self::details($b, 'client') . Mailer::calendarButtons(calendar_links($b, $token)) . self::manageNote(),
                    ['label' => 'Reschedule or cancel', 'url' => $manage]
                ),
                ['content' => booking_ics($b, 'REQUEST', 'client', ['manage_url' => $manage]), 'method' => 'REQUEST'],
                self::hostAddress($b)
            );
        }

        self::toHosts($b, 'created',
            ($pending ? 'Approval needed: ' : 'New booking: ') . $b['event_title'] . ' with ' . $b['client_name'],
            $pending ? 'New booking needs approval' : 'New booking',
            '<p><strong>' . e($b['client_name']) . '</strong> booked <strong>' . e($b['event_title']) . '</strong>' . (self::multiHost() ? ' with ' . e(self::host($b)) : '') . '.</p>',
            ['label' => $pending ? 'Review request' : 'View booking', 'url' => url('admin/bookings.php', ['view' => (int) $b['id']])],
            true
        );
        Inbox::forBooking($b, 'booking_created', ($pending ? 'Approval needed: ' : 'New booking: ') . $b['client_name'], $b['event_title'] . ' · ' . self::hostWhen($b));
        Push::bookingEvent('created', $b);
    }

    public static function bookingConfirmed(array $b): void
    {
        $token  = BookingService::manageToken($b);
        $manage = $token ? manage_url($token) : null;
        if (self::clientOn('confirmed')) {
            $vars = Templates::vars($b, $manage);
            self::send(
                self::client($b),
                Templates::subject('confirmed', $vars),
                Mailer::layout(
                    'Your booking is confirmed',
                    Templates::introHtml('confirmed', $vars) . self::details($b, 'client') . Mailer::calendarButtons(calendar_links($b, $token))
                    . ($manage ? self::manageNote() : '<p style="font-size:13px;color:#64748b">To reschedule or cancel, use the link in your first email.</p>'),
                    $manage ? ['label' => 'Reschedule or cancel', 'url' => $manage] : null
                ),
                ['content' => booking_ics($b, 'REQUEST', 'client', $manage ? ['manage_url' => $manage] : []), 'method' => 'REQUEST'],
                self::hostAddress($b)
            );
        }
        self::toHosts($b, 'confirmed', 'Confirmed: ' . $b['event_title'] . ' with ' . $b['client_name'], 'Booking confirmed',
            '<p>The booking with <strong>' . e($b['client_name']) . '</strong> is now confirmed.</p>',
            ['label' => 'View booking', 'url' => url('admin/bookings.php', ['view' => (int) $b['id']])], false, false, '', true);
        Inbox::forBooking($b, 'booking_confirmed', 'Confirmed: ' . $b['client_name'], $b['event_title'] . ' · ' . self::hostWhen($b));
        Push::bookingEvent('confirmed', $b);
    }

    public static function bookingCancelled(array $b, string $by, string $reason = ''): void
    {
        $quote = static fn (string $t): string => $t === '' ? ''
            : '<p style="margin:16px 0;padding:12px 16px;border-left:3px solid #e2e8f0;color:#475569"><em>' . nl2br(e($t)) . '</em></p>';
        $reasonHtml = $quote($reason);

        if (self::clientOn('cancelled')) {
            $vars = Templates::vars($b);
            $intro = Templates::introHtml('cancelled', $vars);
            if ($by === 'admin' && setting('tpl_cancelled_intro') === null) {
                $intro = '<p>Hi ' . e($vars['first_name']) . ', unfortunately ' . e($vars['host_name']) . ' had to cancel this meeting.</p>';
            }
            $button = !empty($b['event_slug']) && (int) ($b['event_active'] ?? 0) === 1
                ? ['label' => 'Book a new time', 'url' => booking_url((string) $b['event_slug'])]
                : null;
            self::send(
                self::client($b),
                Templates::subject('cancelled', $vars),
                Mailer::layout('Meeting cancelled', $intro . ($by === 'client' ? $quote(without_links($reason)) : $reasonHtml) . self::details($b, 'client', true)
                    . '<p style="font-size:13px;color:#64748b">The attached update removes the meeting from most calendars automatically.</p>', $button),
                ['content' => booking_ics($b, 'CANCEL', 'client'), 'method' => 'CANCEL', 'filename' => 'cancel.ics'],
                self::hostAddress($b)
            );
        }

        self::toHosts($b, 'cancelled',
            ($by === 'client' ? 'Cancelled by client: ' : 'Cancelled: ') . $b['event_title'] . ' with ' . $b['client_name'],
            $by === 'client' ? 'A client cancelled' : 'Booking cancelled',
            '<p><strong>' . e($b['client_name']) . '</strong>' . ($by === 'client' ? ' cancelled their booking.' : "'s booking was cancelled by an admin.") . '</p>' . $reasonHtml,
            ['label' => 'Open booking', 'url' => url('admin/bookings.php', ['view' => (int) $b['id']])], false, true, '', $by !== 'client'
        );
        Inbox::forBooking($b, 'booking_cancelled', 'Cancelled: ' . $b['client_name'], $b['event_title'] . ' · ' . self::hostWhen($b) . ($reason !== '' ? ' · “' . mb_strimwidth($reason, 0, 80, '…') . '”' : ''));
        Push::bookingEvent('cancelled', $b);
    }

    public static function bookingRescheduled(array $new, array $old, string $token, string $by): void
    {
        $manage = manage_url($token);
        if (self::clientOn('rescheduled')) {
            $vars = Templates::vars($new, $manage);
            $was  = '<p style="font-size:13px;color:#64748b">Previously: <s>' . e(fmt_range($old['start_utc'], $old['end_utc'], $old['client_timezone'])) . '</s></p>';
            self::send(
                self::client($new),
                Templates::subject('rescheduled', $vars),
                Mailer::layout('Meeting rescheduled', Templates::introHtml('rescheduled', $vars) . self::details($new, 'client') . $was
                    . Mailer::calendarButtons(calendar_links($new, $token)) . self::manageNote(), ['label' => 'Reschedule or cancel', 'url' => $manage]),
                ['content' => booking_ics($new, 'REQUEST', 'client', ['manage_url' => $manage]), 'method' => 'REQUEST'],
                self::hostAddress($new)
            );
        }
        $wasHost = '<p style="font-size:13px;color:#64748b">Previously: <s>' . e(fmt_range($old['start_utc'], $old['end_utc'], self::hostTz($new))) . '</s></p>';
        self::toHosts($new, 'rescheduled', 'Rescheduled: ' . $new['event_title'] . ' with ' . $new['client_name'],
            $by === 'client' ? 'A client rescheduled' : 'Booking rescheduled',
            '<p><strong>' . e($new['client_name']) . '</strong>' . ($by === 'client' ? ' moved their booking.' : "'s booking was moved.") . '</p>',
            ['label' => 'View booking', 'url' => url('admin/bookings.php', ['view' => (int) $new['id']])], true, false, $wasHost, $by !== 'client');
        Inbox::forBooking($new, 'booking_rescheduled', 'Rescheduled: ' . $new['client_name'], $new['event_title'] . ' · now ' . self::hostWhen($new));
        Push::bookingEvent('rescheduled', $new);
    }

    /** The Meet link was created after the confirmation email had already gone out. */
    public static function meetingLinkReady(array $b): void
    {
        if (!self::clientOn('confirmed') || empty($b['meet_url'])) {
            return;
        }
        $token  = BookingService::manageToken($b);
        $manage = $token ? manage_url($token) : null;
        self::send(
            self::client($b),
            'Video link for ' . $b['event_title'],
            Mailer::layout(
                'Your video link is ready',
                '<p>Hi ' . e(Templates::vars($b, $manage)['first_name']) . ', here is the link to join your meeting: <a href="' . e($b['meet_url']) . '">' . e($b['meet_url']) . '</a></p>'
                . self::details($b, 'client'),
                $manage ? ['label' => 'Reschedule or cancel', 'url' => $manage] : null
            ),
            ['content' => booking_ics($b, 'REQUEST', 'client', $manage ? ['manage_url' => $manage] : []), 'method' => 'REQUEST'],
            self::hostAddress($b)
        );
    }

    /** Reminder $offset minutes before the meeting. Returns true if sent. */
    public static function reminder(array $b, int $offset): bool
    {
        if (!setting_bool('send_client_emails', true)) {
            return false;
        }
        $token  = BookingService::manageToken($b);
        $manage = $token ? manage_url($token) : null;
        $vars   = Templates::vars($b, $manage, self::timeUntil($b, $offset));

        return self::send(
            self::client($b),
            Templates::subject('reminder', $vars),
            Mailer::layout(
                $offset <= 120 ? 'Starting soon' : 'Upcoming meeting',
                Templates::introHtml('reminder', $vars) . self::details($b, 'client') . Mailer::calendarButtons(calendar_links($b, $token))
                . ($manage ? '<p style="font-size:13px;color:#64748b">Can\'t make it? Use the button below to reschedule or cancel.</p>' : ''),
                $manage ? ['label' => 'Reschedule or cancel', 'url' => $manage] : null
            ),
            null,
            self::hostAddress($b)
        );
    }

    // =================================================================

    /**
     * Email the booking's host (if their preference allows) + the team copy.
     * $skipActor: the change was made in the admin panel; don't email the
     * person who just did it if that is the host themselves.
     */
    private static function toHosts(array $b, string $event, string $subject, string $heading, string $intro, array $button, bool $attachIcs, bool $struck = false, string $extra = '', bool $skipActor = false): void
    {
        if (!setting_bool('send_admin_emails', true)) {
            return;
        }
        $recipients = [];
        $hostId = (int) $b['user_id'];
        $actor  = PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE ? Auth::id() : null;
        if (!empty($b['host_email']) && Prefs::bool($hostId, 'alert_email_' . $event) && !($skipActor && $actor === $hostId)) {
            $recipients[strtolower((string) $b['host_email'])] = ['email' => $b['host_email'], 'name' => $b['host_name'] ?? ''];
        }
        // Team copy (Settings → Notifications): every host's created/cancelled/rescheduled
        // bookings. Skipped when it is the host's own address (their preference rules).
        $team = setting('admin_notify_email');
        if ($team && $event !== 'confirmed' && strtolower($team) !== strtolower((string) ($b['host_email'] ?? ''))) {
            $recipients[strtolower($team)] = ['email' => $team, 'name' => 'Team'];
        }
        foreach ($recipients as $to) {
            self::send(
                $to,
                $subject,
                Mailer::layout($heading, $intro . self::details($b, 'host', $struck) . $extra, $button, 'Change these alerts in Admin → Notifications.'),
                $attachIcs ? ['content' => booking_ics($b, 'PUBLISH', 'host'), 'method' => 'PUBLISH', 'filename' => 'booking.ics'] : null,
                self::client($b)
            );
        }
    }

    private static function send(array $to, string $subject, string $html, ?array $ics = null, ?array $replyTo = null): bool
    {
        if (empty($to['email'])) {
            return false;
        }
        try {
            $mailer = Mailer::fromSettings();
            $msg    = ['to' => $to, 'subject' => $subject, 'html' => $html];
            if ($ics) {
                $msg['ics'] = $ics;
            }
            if ($replyTo && !empty($replyTo['email'])) {
                $msg['reply_to'] = $replyTo;
            }
            if (!$mailer->send($msg)) {
                log_message('mail', 'Notification failed (' . $subject . '): ' . $mailer->lastError());
                return false;
            }
            return true;
        } catch (Throwable $e) {
            log_message('mail', 'Notification error (' . $subject . '): ' . $e->getMessage());
            return false;
        }
    }

    private static function details(array $b, string $audience, bool $struck = false): string
    {
        $tz   = $audience === 'client' ? (string) $b['client_timezone'] : self::hostTz($b);
        $when = fmt_range($b['start_utc'], $b['end_utc'], $tz);
        $rows = [
            'What'  => $b['event_title'] . ($audience === 'client' ? ' with ' . self::host($b) : ''),
            'When'  => $struck ? $when . ' (cancelled)' : $when,
            'Where' => $b['location'] ?? '',
        ];
        if ($audience === 'host') {
            $rows['Host']   = self::multiHost() ? self::host($b) : '';
            $rows['Client'] = $b['client_name'] . ' <' . $b['client_email'] . '>';
            $rows['Phone']  = $b['client_phone'] ?? '';
            $rows['Client timezone'] = $b['client_timezone'];
        }
        $safe = static fn (?string $t): string => $audience === 'client' ? without_links($t) : (string) $t;
        $rows['Notes'] = $safe($b['client_notes'] ?? '');
        foreach (booking_answers($b) as $a) {
            $rows[mb_strimwidth((string) $a['label'], 0, 60, '…')] = $a['answer'] !== '' ? $safe($a['answer']) : '—';
        }
        if ($b['status'] === 'pending') {
            $rows['Status'] = 'Awaiting confirmation';
        }
        return Mailer::detailsTable($rows);
    }

    private static function manageNote(): string
    {
        return '<p style="font-size:13px;color:#64748b">Keep this email: the button below is your private link to reschedule or cancel.</p>';
    }

    private static function timeUntil(array $b, int $offset): string
    {
        $start = in_tz($b['start_utc'], (string) $b['client_timezone']);
        if ($offset <= 90) {
            return 'in ' . ($offset >= 55 ? 'about an hour' : $offset . ' minutes');
        }
        $tomorrow = (new DateTimeImmutable('tomorrow', $start->getTimezone()))->format('Y-m-d');
        $today    = (new DateTimeImmutable('today', $start->getTimezone()))->format('Y-m-d');
        return match ($start->format('Y-m-d')) {
            $today    => 'today at ' . fmt_time($start, $start->getTimezone()),
            $tomorrow => 'tomorrow at ' . fmt_time($start, $start->getTimezone()),
            default   => 'on ' . $start->format('l, M j'),
        };
    }

    private static function host(array $b): string
    {
        return (string) (($b['host_name'] ?? null) ?: setting('site_name', 'Host'));
    }

    private static function hostTz(array $b): string
    {
        $tz = (string) ($b['host_timezone'] ?? '');
        return $tz !== '' && valid_timezone($tz) ? $tz : site_tz()->getName();
    }

    private static function hostWhen(array $b): string
    {
        return fmt_range($b['start_utc'], $b['end_utc'], self::hostTz($b));
    }

    private static function client(array $b): array
    {
        return ['email' => $b['client_email'], 'name' => $b['client_name']];
    }

    private static function hostAddress(array $b): ?array
    {
        $email = ($b['host_email'] ?? null) ?: (setting('organizer_email') ?? setting('admin_notify_email'));
        return $email ? ['email' => $email, 'name' => self::host($b)] : null;
    }

    private static function multiHost(): bool
    {
        static $multi = null;
        return $multi ??= (int) Database::value('SELECT COUNT(*) FROM users WHERE is_active = 1') > 1;
    }

    /** Client emails: master switch + per-event switch. */
    private static function clientOn(string $event): bool
    {
        return setting_bool('send_client_emails', true) && setting_bool('notify_client_' . $event, true);
    }
}
