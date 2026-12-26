<?php
declare(strict_types=1);

/**
 * Editable client email templates (subject + intro) with placeholders.
 * Stored in settings as tpl_{type}_subject / tpl_{type}_intro; empty = default.
 *
 * Placeholders: {client_name} {first_name} {event_title} {host_name}
 *   {date_time} {date} {time} {timezone} {location} {duration}
 *   {manage_url} {site_name} {time_until}
 */
final class Templates
{
    public const TYPES = [
        'created'     => ['Booking confirmed', 'Confirmed: {event_title} with {host_name} on {date}',
                          "Hi {first_name}, you're booked with {host_name}. A calendar invite is attached."],
        'pending'     => ['Request received (needs approval)', 'Request received: {event_title} with {host_name} on {date}',
                          "Thanks, {first_name}! Your request has been received. {host_name} will review it and you'll get an email once it's confirmed."],
        'confirmed'   => ['Approved by host', 'Confirmed: {event_title} with {host_name} on {date}',
                          'Good news, {first_name}! {host_name} has confirmed your meeting. The updated calendar invite is attached.'],
        'cancelled'   => ['Cancelled', 'Cancelled: {event_title} with {host_name} on {date}',
                          'Hi {first_name}, your meeting on {date_time} has been cancelled.'],
        'rescheduled' => ['Rescheduled', 'Rescheduled: {event_title} with {host_name} on {date}',
                          'Hi {first_name}, your meeting has moved to {date_time}. Your calendar invite has been updated.'],
        'reminder'    => ['Reminder', 'Reminder: {event_title} with {host_name} {time_until}',
                          'Hi {first_name}, this is a friendly reminder of your meeting with {host_name} {time_until} ({date_time}).'],
    ];

    public const PLACEHOLDERS = ['client_name', 'first_name', 'event_title', 'host_name', 'date_time', 'date', 'time', 'timezone', 'location', 'duration', 'manage_url', 'site_name', 'time_until'];

    /** Values for a booking (client's timezone). */
    public static function vars(array $b, ?string $manageUrl = null, string $timeUntil = ''): array
    {
        $tz    = (string) ($b['client_timezone'] ?? 'UTC');
        $start = in_tz($b['start_utc'], $tz);
        return [
            'client_name' => (string) $b['client_name'],
            'first_name'  => explode(' ', trim((string) $b['client_name']))[0] ?: (string) $b['client_name'],
            'event_title' => (string) $b['event_title'],
            'host_name'   => (string) (($b['host_name'] ?? null) ?: setting('site_name', 'Host')),
            'date_time'   => fmt_range($b['start_utc'], $b['end_utc'], $tz),
            'date'        => $start->format('M j'),
            'time'        => fmt_time($start, $tz) . ' ' . $start->format('T'),
            'timezone'    => timezone_label($tz),
            'location'    => (string) ($b['location'] ?? ''),
            'duration'    => fmt_duration((int) $b['duration_minutes']),
            'manage_url'  => $manageUrl ?? '',
            'site_name'   => (string) setting('site_name', 'Scheduler'),
            'time_until'  => $timeUntil,
        ];
    }

    /** Raw template text (custom or default). */
    public static function raw(string $type, string $part): string
    {
        $custom = setting("tpl_{$type}_{$part}");
        return $custom ?? self::TYPES[$type][$part === 'subject' ? 1 : 2];
    }

    public static function subject(string $type, array $vars): string
    {
        return clean_line(self::fill(self::raw($type, 'subject'), $vars), 250);
    }

    /** Intro as safe HTML: escaped, placeholders filled, URLs linked, line breaks kept. */
    public static function introHtml(string $type, array $vars): string
    {
        $text = self::fill(self::raw($type, 'intro'), $vars);
        $html = nl2br(e($text));
        $html = preg_replace('#(https?://[^\s<]+)#', '<a href="$1" style="color:' . brand_hex() . '">$1</a>', $html) ?? $html;
        return '<p>' . $html . '</p>';
    }

    public static function fill(string $tpl, array $vars): string
    {
        return preg_replace_callback('/\{([a-z_]+)\}/', static fn ($m) => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0], $tpl) ?? $tpl;
    }
}
