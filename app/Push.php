<?php
declare(strict_types=1);

/**
 * Instant push alerts: Telegram bot and/or a generic JSON webhook
 * (Slack, Discord, Zapier, Make, n8n...). Two levels:
 *  - personal: each host's own targets (My notifications)
 *  - team:     the Super Admin's site-wide targets (all hosts)
 *
 * Webhook body: {"text": "...", "content": "...", "event": "booking.created", "booking": {...}}
 * "text" is read by Slack, "content" by Discord; automation tools use the rest.
 * Failures are logged and never block a booking.
 */
final class Push
{
    public const EVENTS = ['created' => 'New booking', 'confirmed' => 'Booking confirmed', 'cancelled' => 'Booking cancelled', 'rescheduled' => 'Booking rescheduled'];

    public static function validTelegramToken(string $t): bool
    {
        return (bool) preg_match('/^\d{5,15}:[A-Za-z0-9_-]{30,60}$/', $t);
    }

    public static function validChatId(string $c): bool
    {
        return (bool) preg_match('/^(-?\d{3,20}|@[A-Za-z0-9_]{5,32})$/', $c);
    }

    /** Fan a booking event out to the host's and the team's targets. */
    public static function bookingEvent(string $event, array $b): void
    {
        $text    = self::message($event, $b);
        $payload = self::payload($event, $b, $text);
        $sent    = [];

        $hostId = (int) $b['user_id'];
        if (Prefs::bool($hostId, 'push_' . $event)) {
            self::deliver(Prefs::get($hostId, 'telegram_token_enc'), Prefs::get($hostId, 'telegram_chat_id'), Prefs::get($hostId, 'webhook_url_enc'), $text, $payload, $sent);
        }
        if (in_array($event, array_map('trim', explode(',', (string) setting('team_push_events', ''))), true)) {
            self::deliver(setting('team_telegram_token_enc'), setting('team_telegram_chat_id'), setting('team_webhook_url_enc'), $text, $payload, $sent);
        }
    }

    /** Send a test message to the given (encrypted) targets. Returns [label => true|error]. */
    public static function test(?string $tgTokenEnc, ?string $chatId, ?string $webhookEnc): array
    {
        $text = '✅ Test notification from ' . setting('site_name', 'your scheduler') . '. Push alerts are working!';
        $payload = ['text' => $text, 'content' => $text, 'event' => 'test', 'site' => setting('site_name', 'Scheduler'), 'sent_at' => gmdate('c')];
        $results = [];
        if ($tgTokenEnc && $chatId) {
            try {
                self::telegram(decrypt_secret($tgTokenEnc), $chatId, $text);
                $results['Telegram'] = true;
            } catch (Throwable $e) {
                $results['Telegram'] = $e->getMessage();
            }
        }
        if ($webhookEnc) {
            try {
                self::webhook(decrypt_secret($webhookEnc), $payload);
                $results['Webhook'] = true;
            } catch (Throwable $e) {
                $results['Webhook'] = $e->getMessage();
            }
        }
        return $results;
    }

    // -----------------------------------------------------------------

    private static function deliver(?string $tgEnc, ?string $chat, ?string $hookEnc, string $text, array $payload, array &$sent): void
    {
        if ($tgEnc && $chat) {
            $token = decrypt_secret($tgEnc);
            $key = 'tg:' . $token . ':' . $chat;
            if ($token !== '' && !isset($sent[$key])) {
                $sent[$key] = true;
                try {
                    self::telegram($token, $chat, $text);
                } catch (Throwable $e) {
                    log_message('push', 'Telegram failed: ' . $e->getMessage());
                }
            }
        }
        if ($hookEnc) {
            $url = decrypt_secret($hookEnc);
            if ($url !== '' && !isset($sent['wh:' . $url])) {
                $sent['wh:' . $url] = true;
                try {
                    self::webhook($url, $payload);
                } catch (Throwable $e) {
                    log_message('push', 'Webhook failed (' . parse_url($url, PHP_URL_HOST) . '): ' . $e->getMessage());
                }
            }
        }
    }

    private static function telegram(string $token, string $chatId, string $text): void
    {
        if (!self::validTelegramToken($token) || !self::validChatId($chatId)) {
            throw new InvalidArgumentException('Invalid Telegram bot token or chat ID.');
        }
        $res = HttpClient::postJson('https://api.telegram.org/bot' . $token . '/sendMessage', [
            'chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => true,
        ]);
        $data = json_decode($res['body'], true);
        if ($res['status'] !== 200 || empty($data['ok'])) {
            throw new RuntimeException('Telegram: ' . ($data['description'] ?? 'HTTP ' . $res['status']) . (($data['error_code'] ?? 0) === 400 ? ' (did you send /start to the bot, and is the chat ID right?)' : ''));
        }
    }

    private static function webhook(string $url, array $payload): void
    {
        $res = HttpClient::postJson($url, $payload);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('Webhook answered HTTP ' . $res['status'] . ($res['body'] !== '' ? ': ' . mb_substr(strip_tags($res['body']), 0, 120) : ''));
        }
    }

    private static function message(string $event, array $b): string
    {
        $icon = ['created' => '📅', 'confirmed' => '✅', 'cancelled' => '❌', 'rescheduled' => '🔁'][$event] ?? '🔔';
        $tz   = (string) (($b['host_timezone'] ?? '') ?: site_tz()->getName());
        $lines = [
            $icon . ' ' . (self::EVENTS[$event] ?? 'Booking update') . ': ' . $b['event_title'],
            '👤 ' . $b['client_name'] . ' <' . $b['client_email'] . '>' . (!empty($b['client_phone']) ? ' · ' . $b['client_phone'] : ''),
            '🕒 ' . fmt_range($b['start_utc'], $b['end_utc'], $tz),
        ];
        if (!empty($b['host_name'])) {
            $lines[] = '🧑‍💼 Host: ' . $b['host_name'];
        }
        if ($event === 'cancelled' && !empty($b['cancel_reason'])) {
            $lines[] = '💬 ' . mb_strimwidth((string) $b['cancel_reason'], 0, 200, '…');
        }
        $lines[] = url('admin/bookings.php', ['view' => (int) $b['id']]);
        return implode("\n", $lines);
    }

    private static function payload(string $event, array $b, string $text): array
    {
        return [
            'text'    => $text,
            'content' => $text,
            'event'   => 'booking.' . $event,
            'booking' => [
                'id'              => (int) $b['id'],
                'reference'       => substr((string) $b['uid'], 0, 8),
                'status'          => $b['status'],
                'event_title'     => $b['event_title'],
                'host'            => $b['host_name'] ?? null,
                'client_name'     => $b['client_name'],
                'client_email'    => $b['client_email'],
                'client_phone'    => $b['client_phone'],
                'client_timezone' => $b['client_timezone'],
                'start_utc'       => gmdate('c', strtotime($b['start_utc'] . ' UTC')),
                'end_utc'         => gmdate('c', strtotime($b['end_utc'] . ' UTC')),
                'location'        => $b['location'] ?? null,
                'answers'         => booking_answers($b),
                'admin_url'       => url('admin/bookings.php', ['view' => (int) $b['id']]),
            ],
            'sent_at' => gmdate('c'),
        ];
    }
}
