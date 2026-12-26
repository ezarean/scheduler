<?php
declare(strict_types=1);

/**
 * Zero-dependency mailer: built-in SMTP client (STARTTLS / SSL, AUTH LOGIN
 * or PLAIN) with optional fallback to PHP mail(). Configured from Settings.
 *
 *   $mailer = Mailer::fromSettings();
 *   $ok = $mailer->send([
 *       'to'       => ['email' => 'client@example.com', 'name' => 'Jane Doe'],
 *       'reply_to' => ['email' => 'me@example.com', 'name' => 'Me'],   // optional
 *       'subject'  => 'Your booking is confirmed',
 *       'html'     => Mailer::layout('You are booked!', '<p>...</p>', ['label' => 'Manage', 'url' => $url]),
 *       'text'     => '...',                                           // optional (auto from html)
 *       'ics'      => ['content' => booking_ics($b, 'REQUEST'), 'method' => 'REQUEST'], // optional
 *       'attachments' => [['filename' => 'x.pdf', 'content' => $bytes, 'mime' => 'application/pdf']],
 *   ]);
 *   if (!$ok) log_message('mail', $mailer->lastError());
 */
final class Mailer
{
    private ?string $lastError = null;
    private string $usedTransport = '';
    private array $transcript = [];
    private array $steps = [];

    /**
     * @param array $cfg transport ('smtp'|'mail'), from_email, from_name,
     *   smtp_host, smtp_port, smtp_encryption ('tls'|'ssl'|'none'),
     *   smtp_username, smtp_password, smtp_timeout, smtp_verify_peer,
     *   fallback_to_mail, use_f_param
     */
    public function __construct(private array $cfg)
    {
    }

    /** Build a mailer from the settings table. */
    public static function fromSettings(): self
    {
        return new self([
            'transport'        => setting('mail_transport', 'mail'),
            'from_email'       => setting('mail_from_email', ''),
            'from_name'        => setting('mail_from_name', setting('site_name', 'Scheduler')),
            'smtp_host'        => setting('smtp_host', ''),
            'smtp_port'        => setting_int('smtp_port', 587),
            'smtp_encryption'  => setting('smtp_encryption', 'tls'),
            'smtp_username'    => setting('smtp_username', ''),
            'smtp_password'    => decrypt_secret(setting('smtp_password_enc')),
            'smtp_timeout'     => setting_int('smtp_timeout', 15),
            'smtp_verify_peer' => setting_bool('smtp_verify_peer', true),
            'fallback_to_mail' => setting_bool('smtp_fallback_to_mail', true),
            'use_f_param'      => setting_bool('mail_use_f_param', true),
        ]);
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /** 'smtp', 'mail' or 'mail (fallback)' after a send. */
    public function usedTransport(): string
    {
        return $this->usedTransport;
    }

    /** Step-by-step diagnostics of the last attempt (see SmtpClient::steps()). */
    public function steps(): array
    {
        return $this->steps;
    }

    /** SMTP conversation of the last attempt (credentials redacted). */
    public function transcript(): array
    {
        return $this->transcript;
    }

    /** Send a message. Returns true on success. */
    public function send(array $message): bool
    {
        $this->lastError     = null;
        $this->usedTransport = '';
        $this->transcript    = [];
        $this->steps         = [];

        try {
            [$headers, $body, $recipients, $from] = $this->compose($message);
        } catch (InvalidArgumentException $e) {
            $this->lastError = $e->getMessage();
            log_message('mail', 'Rejected message: ' . $e->getMessage());
            return false;
        }

        $subject = (string) $headers['Subject'];
        $toList  = implode(', ', $recipients);

        if (($this->cfg['transport'] ?? 'mail') === 'smtp') {
            try {
                $smtp = new SmtpClient(
                    (string) $this->cfg['smtp_host'],
                    (int) $this->cfg['smtp_port'],
                    (string) $this->cfg['smtp_encryption'],
                    (string) $this->cfg['smtp_username'],
                    (string) $this->cfg['smtp_password'],
                    (int) $this->cfg['smtp_timeout'],
                    (bool) $this->cfg['smtp_verify_peer'],
                    $this->ehloDomain($from)
                );
                $smtp->send($from, $recipients, $this->headerBlock($headers) . "\r\n" . $body);
                $this->transcript    = $smtp->transcript();
                $this->steps         = $smtp->steps();
                $this->usedTransport = 'smtp';
                log_message('mail', "SENT via SMTP to {$toList}: {$this->plainSubject($message)}");
                self::health(true, 'smtp');
                return true;
            } catch (Throwable $e) {
                $this->transcript = isset($smtp) ? $smtp->transcript() : [];
                $this->steps      = isset($smtp) ? $smtp->steps() : [[
                    'name' => 'SMTP settings', 'ok' => false, 'detail' => $e->getMessage(), 'ms' => 0,
                    'hint' => 'Fill in the SMTP host and port in Settings → Email delivery.',
                ]];
                $this->lastError  = 'SMTP: ' . $e->getMessage();
                log_message('mail', "SMTP FAILED to {$toList}: " . $e->getMessage());

                if (empty($this->cfg['fallback_to_mail'])) {
                    return false;
                }
            }
        }

        // PHP mail() — primary transport or fallback.
        $fallback = ($this->cfg['transport'] ?? 'mail') === 'smtp';
        $mailOk   = $this->sendWithMail($headers, $body, $from, $subject);
        $this->steps[] = [
            'name'   => $fallback ? 'Fallback: PHP mail()' : 'PHP mail()',
            'ok'     => $mailOk,
            'detail' => $mailOk ? 'Accepted by the local mail system (this does NOT guarantee delivery to the inbox)' : 'mail() returned false',
            'hint'   => $mailOk ? '' : 'PHP mail() is disabled or broken on this server. Configure SMTP instead.',
            'ms'     => 0,
        ];
        if ($mailOk) {
            $this->usedTransport = $fallback ? 'mail (fallback)' : 'mail';
            $this->lastError     = null;
            log_message('mail', 'SENT via ' . $this->usedTransport . " to {$toList}: {$this->plainSubject($message)}");
            self::health(true, $this->usedTransport, $fallback ? (string) ($this->steps[0]['detail'] ?? 'SMTP failed') : null);
            return true;
        }

        $this->lastError = ($this->lastError ? $this->lastError . ' | ' : '') . 'mail(): the server refused the message.';
        log_message('mail', "mail() FAILED to {$toList}");
        self::health(false, '', $this->lastError);
        return false;
    }

    /**
     * Environment checks shown in Settings → Email delivery.
     * @return array<array{label:string,status:string,detail:string}> status: ok|warn|fail|info
     */
    public static function preflight(): array
    {
        $checks = [];
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $mailOn   = function_exists('mail') && !in_array('mail', $disabled, true);
        $checks[] = ['label' => 'PHP mail() function', 'status' => $mailOn ? 'ok' : 'fail',
            'detail' => $mailOn ? 'Available (sendmail: ' . ((string) ini_get('sendmail_path') ?: 'not set') . ')' : 'Disabled by your host (disable_functions). Use SMTP.'];
        $checks[] = ['label' => 'OpenSSL (needed for SSL/STARTTLS)', 'status' => extension_loaded('openssl') ? 'ok' : 'fail',
            'detail' => extension_loaded('openssl') ? OPENSSL_VERSION_TEXT : 'Enable the openssl extension in cPanel → Select PHP Version.'];

        $from       = (string) setting('mail_from_email', '');
        $fromDomain = strtolower((string) substr((string) strrchr($from, '@'), 1));
        $siteDomain = strtolower((string) preg_replace('/^www\./', '', (string) parse_url((string) config('base_url'), PHP_URL_HOST)));
        $match      = $fromDomain !== '' && ($fromDomain === $siteDomain || str_ends_with($siteDomain, '.' . $fromDomain) || str_ends_with($fromDomain, '.' . $siteDomain));
        $checks[] = ['label' => 'Sender domain matches this site', 'status' => $match ? 'ok' : 'warn',
            'detail' => $match ? "{$fromDomain}" : "Sender is @{$fromDomain} but the site is {$siteDomain}. Mail may be rejected (SPF/DMARC) unless the SMTP account belongs to @{$fromDomain}."];

        if ($fromDomain !== '' && function_exists('dns_get_record')) {
            $spf = '';
            foreach ((array) @dns_get_record($fromDomain, DNS_TXT) as $r) {
                if (str_starts_with(strtolower((string) ($r['txt'] ?? '')), 'v=spf1')) {
                    $spf = (string) $r['txt'];
                }
            }
            $checks[] = ['label' => 'SPF record', 'status' => $spf !== '' ? 'ok' : 'warn',
                'detail' => $spf !== '' ? $spf : "No SPF record found for {$fromDomain}. Fix it in cPanel → Email Deliverability."];
            $dkim = (array) @dns_get_record('default._domainkey.' . $fromDomain, DNS_TXT);
            $checks[] = ['label' => 'DKIM (cPanel default selector)', 'status' => $dkim ? 'ok' : 'info',
                'detail' => $dkim ? 'default._domainkey found' : 'Not found under "default". Check cPanel → Email Deliverability.'];
        }

        $smtpReady = setting('smtp_host') !== null && setting('smtp_username') !== null && setting('smtp_password_enc') !== null;
        $checks[] = ['label' => 'SMTP configured', 'status' => $smtpReady ? 'ok' : (setting('mail_transport', 'smtp') === 'smtp' ? 'warn' : 'info'),
            'detail' => $smtpReady ? setting('smtp_host') . ':' . setting('smtp_port') . ' as ' . setting('smtp_username') : 'Host, username or password missing.'];
        return $checks;
    }

    /** Remember the last delivery result for Settings → Health. */
    private static function health(bool $ok, string $via, ?string $error = null): void
    {
        try {
            if ($ok) {
                setting_set('mail_last_ok_at', gmdate('Y-m-d H:i:s'));
                setting_set('mail_last_via', $via);
            }
            if (!$ok || $error) {
                setting_set('mail_last_error_at', gmdate('Y-m-d H:i:s'));
                setting_set('mail_last_error', mb_substr((string) $error, 0, 300));
            }
        } catch (Throwable) {
            // Health tracking must never break sending.
        }
    }

    // =================================================================
    // Message composition (RFC 5322 / MIME)
    // =================================================================

    /**
     * @return array{0: array<string,string>, 1: string, 2: string[], 3: string}
     *         headers, body, recipient emails, envelope sender
     */
    private function compose(array $m): array
    {
        $fromEmail = valid_email((string) ($this->cfg['from_email'] ?? ''));
        if ($fromEmail === null) {
            throw new InvalidArgumentException('Sender address (mail_from_email) is missing or invalid.');
        }
        $fromName = clean_line((string) ($this->cfg['from_name'] ?? ''), 100);

        $to = $this->normalizeAddresses($m['to'] ?? []);
        if (!$to) {
            throw new InvalidArgumentException('No valid recipient address.');
        }
        $bcc = $this->normalizeAddresses($m['bcc'] ?? []);

        $subject = clean_line((string) ($m['subject'] ?? ''), 250);
        $html    = (string) ($m['html'] ?? '');
        $text    = (string) ($m['text'] ?? ($html !== '' ? self::htmlToText($html) : ''));
        $domain  = substr((string) strrchr($fromEmail, '@'), 1) ?: 'localhost';

        $headers = [
            'Date'         => gmdate('D, d M Y H:i:s') . ' +0000',
            'From'         => $this->formatAddress($fromEmail, $fromName),
            'To'           => implode(', ', array_map(fn ($a) => $this->formatAddress($a[0], $a[1]), $to)),
            'Subject'      => $this->encodeHeader($subject),
            'Message-ID'   => '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
            'MIME-Version' => '1.0',
        ];

        $replyTo = $this->normalizeAddresses($m['reply_to'] ?? []);
        if ($replyTo) {
            $headers['Reply-To'] = $this->formatAddress($replyTo[0][0], $replyTo[0][1]);
        }
        $headers['X-Auto-Response-Suppress'] = 'OOF, AutoReply';

        // multipart/alternative: text, html, and (optionally) the inline calendar part
        $alt      = 'alt_' . bin2hex(random_bytes(12));
        $altBody  = $this->part('text/plain; charset=UTF-8', $text, $alt);
        if ($html !== '') {
            $altBody .= $this->part('text/html; charset=UTF-8', $html, $alt);
        }
        $ics = $m['ics'] ?? null;
        if (is_array($ics) && !empty($ics['content'])) {
            $method   = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($ics['method'] ?? 'REQUEST')));
            $altBody .= $this->part('text/calendar; charset=UTF-8; method=' . $method, (string) $ics['content'], $alt);
        }
        $altBody .= "--{$alt}--\r\n";

        $attachments = $m['attachments'] ?? [];
        if (is_array($ics) && !empty($ics['content'])) {
            // Also attach as a file: Apple Mail & Outlook show an "Add to calendar" chip.
            $attachments[] = [
                'filename' => $ics['filename'] ?? ($method === 'CANCEL' ? 'cancel.ics' : 'invite.ics'),
                'content'  => (string) $ics['content'],
                'mime'     => 'application/ics',
            ];
        }

        if (!$attachments) {
            $headers['Content-Type'] = 'multipart/alternative; boundary="' . $alt . '"';
            return [$headers, $altBody, array_merge(array_column($to, 0), array_column($bcc, 0)), $fromEmail];
        }

        $mixed = 'mix_' . bin2hex(random_bytes(12));
        $headers['Content-Type'] = 'multipart/mixed; boundary="' . $mixed . '"';

        $body  = "This is a multi-part message in MIME format.\r\n\r\n";
        $body .= "--{$mixed}\r\nContent-Type: multipart/alternative; boundary=\"{$alt}\"\r\n\r\n{$altBody}\r\n";
        foreach ($attachments as $att) {
            $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($att['filename'] ?? 'file')) ?: 'file';
            $mime = preg_match('#^[a-z]+/[a-z0-9.+-]+$#i', (string) ($att['mime'] ?? '')) ? $att['mime'] : 'application/octet-stream';
            $body .= "--{$mixed}\r\n"
                   . "Content-Type: {$mime}; name=\"{$name}\"\r\n"
                   . "Content-Disposition: attachment; filename=\"{$name}\"\r\n"
                   . "Content-Transfer-Encoding: base64\r\n\r\n"
                   . chunk_split(base64_encode((string) ($att['content'] ?? '')), 76, "\r\n");
        }
        $body .= "--{$mixed}--\r\n";

        return [$headers, $body, array_merge(array_column($to, 0), array_column($bcc, 0)), $fromEmail];
    }

    /** One base64-encoded MIME part inside a boundary. */
    private function part(string $contentType, string $content, string $boundary): string
    {
        return "--{$boundary}\r\n"
             . "Content-Type: {$contentType}\r\n"
             . "Content-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($content), 76, "\r\n");
    }

    /** Accepts 'a@b.c', ['email'=>..,'name'=>..], or a list of either. Returns [[email, name], ...]. */
    private function normalizeAddresses(mixed $input): array
    {
        if ($input === null || $input === '' || $input === []) {
            return [];
        }
        if (is_string($input) || (is_array($input) && isset($input['email']))) {
            $input = [$input];
        }
        $out = [];
        foreach ((array) $input as $item) {
            $email = is_array($item) ? (string) ($item['email'] ?? '') : (string) $item;
            $name  = is_array($item) ? (string) ($item['name'] ?? '') : '';
            if ($valid = valid_email($email)) {
                $out[] = [$valid, clean_line($name, 100)];
            }
        }
        return $out;
    }

    private function formatAddress(string $email, string $name = ''): string
    {
        if ($name === '') {
            return $email;
        }
        if (preg_match('/^[\x20-\x7E]*$/', $name)) {
            return '"' . addcslashes($name, '"\\') . '" <' . $email . '>';
        }
        return $this->encodeHeader($name) . ' <' . $email . '>';
    }

    /** RFC 2047 encoded-word for non-ASCII header text. */
    private function encodeHeader(string $value): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $value)) {
            return $value;
        }
        return mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n", 9);
    }

    /** Serialize headers into a CRLF block (no trailing blank line). */
    private function headerBlock(array $headers): string
    {
        $out = '';
        foreach ($headers as $name => $value) {
            $out .= $name . ': ' . $value . "\r\n";
        }
        return $out;
    }

    private function sendWithMail(array $headers, string $body, string $from, string $subject): bool
    {
        if (!function_exists('mail')) {
            $this->lastError = ($this->lastError ? $this->lastError . ' | ' : '') . 'mail() is disabled on this server.';
            return false;
        }
        $to = $headers['To'];
        unset($headers['To'], $headers['Subject']); // passed as mail() arguments instead

        $params = !empty($this->cfg['use_f_param']) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]*@[A-Za-z0-9.-]+$/', $from) ? '-f' . $from : '';   // no shell tricks
        $block  = rtrim($this->headerBlock($headers), "\r\n");

        return @mail($to, $subject, $body, $block, $params);
    }

    private function ehloDomain(string $from): string
    {
        $host = (string) parse_url((string) config('base_url'), PHP_URL_HOST);
        if ($host === '' || !preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
            $host = substr((string) strrchr($from, '@'), 1) ?: 'localhost';
        }
        return $host;
    }

    private function plainSubject(array $m): string
    {
        return clean_line((string) ($m['subject'] ?? ''), 120);
    }

    /** Readable plain-text version of an HTML email. */
    public static function htmlToText(string $html): string
    {
        $html = preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace_callback(
            '#<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is',
            static fn ($m) => trim(strip_tags($m[2])) . ' (' . $m[1] . ')',
            $html
        ) ?? $html;
        $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</(p|div|h[1-6]|tr|li|table)>#i', "\n\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;
        $text = preg_replace("/\n\s*\n\s*\n+/", "\n\n", $text) ?? $text;
        return trim(implode("\n", array_map('trim', explode("\n", $text))));
    }

    // =================================================================
    // Email layout
    // =================================================================

    /**
     * Branded, inline-styled HTML email (renders well in Gmail, Outlook, Apple Mail).
     * $contentHtml must already be escaped. $button = ['label' => .., 'url' => ..]
     */
    public static function layout(string $heading, string $contentHtml, ?array $button = null, ?string $footerNote = null): string
    {
        $site   = e(setting('site_name', 'Scheduler'));
        $btn    = '';
        if ($button && !empty($button['url'])) {
            $btn = '<table role="presentation" cellspacing="0" cellpadding="0" style="margin:28px 0 8px"><tr>'
                 . '<td style="border-radius:10px;background:' . brand_hex() . '">'
                 . '<a href="' . e($button['url']) . '" style="display:inline-block;padding:12px 22px;font-size:15px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:10px">'
                 . e($button['label'] ?? 'Open') . '</a></td></tr></table>';
        }
        $footer = $footerNote !== null ? e($footerNote) : 'Sent by ' . $site;

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
             . '<title>' . e($heading) . '</title></head>'
             . '<body style="margin:0;padding:0;background:#f4f5f7;font-family:Inter,-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#0f172a">'
             . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f4f5f7;padding:32px 12px"><tr><td align="center">'
             . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px">'
             . '<tr><td style="padding:0 4px 16px;font-size:14px;font-weight:700;color:' . brand_hex() . ';letter-spacing:.2px">' . (logo_url() ? '<img src="' . e((string) logo_url()) . '" alt="' . $site . '" style="max-height:40px;max-width:200px;display:block">' : $site) . '</td></tr>'
             . '<tr><td style="background:#ffffff;border:1px solid #e5e7eb;border-radius:16px;padding:32px;box-shadow:0 1px 2px rgba(16,24,40,.04)">'
             . '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;font-weight:700;color:#0f172a">' . e($heading) . '</h1>'
             . '<div style="font-size:15px;line-height:1.65;color:#334155">' . $contentHtml . '</div>'
             . $btn
             . '</td></tr>'
             . '<tr><td style="padding:18px 4px;font-size:12px;line-height:1.5;color:#94a3b8;text-align:center">' . $footer . '</td></tr>'
             . '</table></td></tr></table></body></html>';
    }

    /** "Add to calendar" button row for emails (Google · Outlook · Office 365 · Apple/.ics). */
    public static function calendarButtons(array $links): string
    {
        $items = [
            'Google'      => $links['google'] ?? null,
            'Outlook'     => $links['outlook'] ?? null,
            'Office 365'  => $links['office365'] ?? null,
            'Apple / ics' => $links['ics'] ?? null,
        ];
        $cells = '';
        foreach ($items as $label => $href) {
            if (!$href) {
                continue;
            }
            $cells .= '<td style="padding:0 6px 6px 0"><a href="' . e($href) . '" style="display:inline-block;padding:7px 12px;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;font-weight:600;color:#334155;text-decoration:none;background:#ffffff">' . e($label) . '</a></td>';
        }
        return $cells === '' ? '' : '<p style="margin:20px 0 6px;font-size:12px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:.04em">Add to calendar</p>'
            . '<table role="presentation" cellspacing="0" cellpadding="0"><tr>' . $cells . '</tr></table>';
    }

    /** Key/value detail table for emails (values are escaped here). */
    public static function detailsTable(array $rows): string
    {
        $html = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:20px 0;border:1px solid #eef0f3;border-radius:12px;background:#f8fafc">';
        foreach ($rows as $label => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $html .= '<tr><td style="padding:10px 16px;font-size:13px;color:#64748b;width:110px;vertical-align:top">' . e($label) . '</td>'
                   . '<td style="padding:10px 16px;font-size:14px;color:#0f172a;font-weight:500">' . ($label === 'Where' ? location_html((string) $value) : nl2br(e($value))) . '</td></tr>';
        }
        return $html . '</table>';
    }
}

/**
 * Minimal SMTP client (RFC 5321) with STARTTLS (RFC 3207), implicit TLS,
 * and AUTH LOGIN / AUTH PLAIN (RFC 4954).
 */
final class SmtpClient
{
    /** @var resource|null */
    private $socket = null;
    private array $log = [];
    private array $steps = [];
    private array $capabilities = [];

    public function __construct(
        private string $host,
        private int $port,
        private string $encryption,   // 'tls' | 'ssl' | 'none'
        private string $username,
        private string $password,
        private int $timeout,
        private bool $verifyPeer,
        private string $ehloDomain
    ) {
        if ($this->host === '' || !preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $this->host)) {
            throw new RuntimeException('SMTP host is missing or invalid.');
        }
        if ($this->port < 1 || $this->port > 65535) {
            throw new RuntimeException('SMTP port is invalid.');
        }
        $this->timeout = max(5, min(60, $this->timeout));
    }

    public function transcript(): array
    {
        return $this->log;
    }

    /** Step-by-step diagnostic log: [['name','ok','detail','hint','ms'], ...] */
    public function steps(): array
    {
        return $this->steps;
    }

    /**
     * Deliver one message. Every phase is recorded in steps() so the admin
     * can see exactly where delivery fails (DNS, port, TLS, auth, sender...).
     * @param string[] $recipients
     */
    public function send(string $from, array $recipients, string $data): void
    {
        try {
            $this->phase('Look up mail server', function (): string {
                if (filter_var(trim($this->host, '[]'), FILTER_VALIDATE_IP)) {
                    return $this->host . ' (IP address)';
                }
                $ips = @gethostbynamel($this->host);
                if (!$ips) {
                    throw new RuntimeException("DNS lookup for {$this->host} failed.");
                }
                return $this->host . ' → ' . implode(', ', array_slice($ips, 0, 3));
            });

            $this->phase("Open connection to port {$this->port}", function (): string {
                $this->connectTcp();
                return 'TCP connection established';
            });

            if ($this->encryption === 'ssl') {
                $this->phase('SSL/TLS handshake (implicit SSL)', function (): string {
                    return $this->enableCrypto();
                });
            }

            $this->phase('Server greeting', function (): string {
                return self::last($this->expect([220]));
            });

            $this->phase('EHLO (server capabilities)', function (): string {
                $this->ehlo();
                return implode(', ', array_keys($this->capabilities)) ?: 'no extensions advertised';
            });

            if ($this->encryption === 'tls') {
                $this->phase('STARTTLS handshake', function (): string {
                    if (!isset($this->capabilities['STARTTLS'])) {
                        throw new RuntimeException('Server does not offer STARTTLS.');
                    }
                    $this->command('STARTTLS', [220]);
                    if ((stream_get_meta_data($this->socket)['unread_bytes'] ?? 0) > 0) {
                        throw new RuntimeException('Unexpected data before encryption started (possible tampering).');
                    }
                    $detail = $this->enableCrypto();
                    $this->ehlo(); // capabilities change after TLS
                    return $detail;
                });
            }

            if ($this->username !== '') {
                $this->phase('Authenticate (' . $this->maskUser() . ')', function (): string {
                    return $this->authenticate();
                });
            }

            $this->phase('Sender accepted (MAIL FROM)', function () use ($from): string {
                return self::last($this->command('MAIL FROM:<' . $from . '>', [250]));
            });
            $this->phase('Recipient accepted (RCPT TO)', function () use ($recipients): string {
                foreach ($recipients as $rcpt) {
                    $this->command('RCPT TO:<' . $rcpt . '>', [250, 251]);
                }
                return count($recipients) . ' recipient(s)';
            });
            $this->phase('Message delivered (DATA)', function () use ($data): string {
                $this->command('DATA', [354]);
                // Normalize line endings and dot-stuff (RFC 5321 §4.5.2).
                $data = preg_replace("/\r\n|\r|\n/", "\r\n", $data) ?? $data;
                $data = preg_replace('/^\./m', '..', $data) ?? $data;
                if (!str_ends_with($data, "\r\n")) {
                    $data .= "\r\n";
                }
                $this->write($data, false);
                return self::last($this->command('.', [250]));
            });

            $this->quit();
        } finally {
            $this->close();
        }
    }

    // -----------------------------------------------------------------

    /** Run one diagnostic phase; on failure attach a human hint and rethrow. */
    private function phase(string $name, callable $fn): void
    {
        $t = microtime(true);
        try {
            $detail = (string) $fn();
            $this->steps[] = ['name' => $name, 'ok' => true, 'detail' => $detail, 'hint' => '', 'ms' => (int) round((microtime(true) - $t) * 1000)];
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $this->steps[] = ['name' => $name, 'ok' => false, 'detail' => $msg, 'hint' => $this->hint($name, $msg), 'ms' => (int) round((microtime(true) - $t) * 1000)];
            throw new RuntimeException($name . ' failed: ' . $msg, 0, $e);
        }
    }

    /** Plain-English explanation for the most common cPanel SMTP failures. */
    private function hint(string $phase, string $msg): string
    {
        $m = strtolower($msg);
        return match (true) {
            str_starts_with($phase, 'Look up') =>
                'The server name does not exist. Use the "Outgoing Server" from cPanel → Email Accounts → Connect Devices (often mail.example.com).',
            str_starts_with($phase, 'Open connection') && (str_contains($m, 'timed out') || str_contains($m, 'timeout')) =>
                "No answer on port {$this->port}: it is probably blocked by a firewall. Many shared hosts block outgoing SMTP to other providers. Try your own cPanel mail server (or 'localhost') on port 465 or 587.",
            str_starts_with($phase, 'Open connection') && str_contains($m, 'refused') =>
                "Nothing is listening on port {$this->port}. Check the port: 465 = SSL, 587 = STARTTLS (25 is often blocked).",
            str_starts_with($phase, 'Open connection') =>
                'The connection failed. Check host and port, or ask your host whether outgoing SMTP is allowed.',
            str_contains($phase, 'handshake') && (str_contains($m, 'certificate') || str_contains($m, 'verify')) =>
                "The server's SSL certificate does not match \"{$this->host}\". Use the exact server name from Connect Devices (e.g. server123.yourhost.com), or as a last resort turn off certificate verification.",
            str_contains($phase, 'handshake') && (str_contains($m, 'wrong version') || str_contains($m, 'unknown protocol') || str_contains($m, 'timed out')) =>
                'Encryption does not match the port. Use SSL with port 465, or STARTTLS with port 587.',
            str_contains($phase, 'handshake') && str_contains($m, 'does not offer starttls') =>
                'This port does not support STARTTLS. Switch to SSL on port 465.',
            str_contains($phase, 'handshake') =>
                'The secure connection could not be established. Try the other encryption mode (465 SSL ↔ 587 STARTTLS).',
            $phase === 'Server greeting' && (str_contains($m, 'timed out') || str_contains($m, 'closed')) =>
                'The server did not greet us. On port 465 choose "SSL/TLS"; on 587 choose "STARTTLS".',
            str_starts_with($phase, 'Authenticate') && (str_contains($m, '535') || str_contains($m, '534') || str_contains($m, 'auth')) =>
                'Wrong username or password. The username is usually the FULL email address, and the password is the mailbox password (not your cPanel login).',
            str_starts_with($phase, 'Sender') =>
                'The server refused the sender address. "Sender email" should be the same mailbox you sign in with (or an alias on that domain).',
            str_starts_with($phase, 'Recipient') && (str_contains($m, 'relay') || str_contains($m, '550') || str_contains($m, '554')) =>
                'Relaying was denied: sign in with a username/password, or check the recipient address.',
            str_starts_with($phase, 'Message') =>
                'The message was rejected (often spam policy). Make sure SPF and DKIM are valid in cPanel → Email Deliverability.',
            default => '',
        };
    }

    private static function last(array $lines): string
    {
        return (string) ($lines[count($lines) - 1] ?? '');
    }

    private function maskUser(): string
    {
        $u = $this->username;
        $at = strpos($u, '@');
        $local = $at === false ? $u : substr($u, 0, $at);
        return mb_substr($local, 0, 2) . str_repeat('•', max(1, mb_strlen($local) - 2)) . ($at === false ? '' : substr($u, $at));
    }

    private function connectTcp(): void
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer'       => $this->verifyPeer,
            'verify_peer_name'  => $this->verifyPeer,
            'allow_self_signed' => !$this->verifyPeer,
            'peer_name'         => trim($this->host, '[]'),
            'SNI_enabled'       => true,
        ]]);

        $errno  = 0;
        $errstr = '';
        $socket = @stream_socket_client(sprintf('tcp://%s:%d', $this->host, $this->port), $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException($errstr !== '' ? $errstr : "error {$errno}");
        }
        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;
    }

    /** Upgrade the socket to TLS; returns protocol/cipher details. */
    private function enableCrypto(): string
    {
        $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }
        error_clear_last();
        $ok = @stream_socket_enable_crypto($this->socket, true, $method);
        if ($ok !== true) {
            $err = error_get_last()['message'] ?? 'TLS negotiation failed';
            $err = preg_replace('/^stream_socket_enable_crypto\(\): /', '', $err);
            throw new RuntimeException($err);
        }
        $meta = stream_get_meta_data($this->socket)['crypto'] ?? [];
        return trim(($meta['protocol'] ?? 'TLS') . ' ' . ($meta['cipher_name'] ?? '')) . ($this->verifyPeer ? ', certificate verified' : ', certificate NOT verified');
    }

    private function ehlo(): void
    {
        try {
            $lines = $this->command('EHLO ' . $this->ehloDomain, [250]);
        } catch (RuntimeException) {
            $this->command('HELO ' . $this->ehloDomain, [250]);
            $this->capabilities = [];
            return;
        }

        $this->capabilities = [];
        foreach (array_slice($lines, 1) as $line) {
            $parts = preg_split('/[\s=]+/', strtoupper(trim(substr($line, 4))));
            $key   = array_shift($parts);
            if ($key !== null && $key !== '') {
                $this->capabilities[$key] = $parts;
            }
        }
    }

    private function authenticate(): string
    {
        $mechanisms = $this->capabilities['AUTH'] ?? [];
        $local = in_array(strtolower(trim($this->host, '[]')), ['localhost', '127.0.0.1', '::1'], true);
        if ($this->encryption === 'none' && !$local) {
            throw new RuntimeException('Refusing to send the SMTP password over an unencrypted connection. Use STARTTLS or SSL.');
        }

        if (in_array('LOGIN', $mechanisms, true) || !$mechanisms) {
            $this->command('AUTH LOGIN', [334]);
            $this->command(base64_encode($this->username), [334], true);
            $this->command(base64_encode($this->password), [235], true);
            return 'AUTH LOGIN accepted';
        }
        if (in_array('PLAIN', $mechanisms, true)) {
            $this->command('AUTH PLAIN ' . base64_encode("\0" . $this->username . "\0" . $this->password), [235], true);
            return 'AUTH PLAIN accepted';
        }
        throw new RuntimeException('Server supports neither AUTH LOGIN nor AUTH PLAIN (offers: ' . implode(', ', $mechanisms) . ').');
    }

    private function quit(): void
    {
        try {
            $this->command('QUIT', [221]);
        } catch (Throwable) {
            // The message is already accepted; ignore QUIT errors.
        }
    }

    private function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
    }

    /** Send a command and require one of the expected reply codes. Returns reply lines. */
    private function command(string $line, array $expect, bool $sensitive = false): array
    {
        $this->write($line . "\r\n", true, $sensitive);
        return $this->expect($expect);
    }

    private function write(string $data, bool $logIt = true, bool $sensitive = false): void
    {
        if ($logIt) {
            $this->log[] = 'C: ' . ($sensitive ? '[credentials hidden]' : rtrim($data));
        } else {
            $this->log[] = 'C: [message body, ' . strlen($data) . ' bytes]';
        }

        $len = strlen($data);
        for ($written = 0; $written < $len; $written += $n) {
            $n = @fwrite($this->socket, substr($data, $written, 8192));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Connection lost while sending data.');
            }
        }
    }

    /** Read a (possibly multi-line) reply and check its code. */
    private function expect(array $codes): array
    {
        $lines = [];
        while (true) {
            $line = @fgets($this->socket, 1024);
            if ($line === false) {
                $meta = stream_get_meta_data($this->socket);
                throw new RuntimeException(!empty($meta['timed_out']) ? 'SMTP server timed out.' : 'SMTP server closed the connection.');
            }
            $line    = rtrim($line, "\r\n");
            $lines[] = $line;
            $this->log[] = 'S: ' . $line;
            // "250-..." continues; "250 ..." (or bare "250") ends the reply.
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }

        $code = (int) substr(end($lines), 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException('Unexpected reply: ' . end($lines));
        }
        return $lines;
    }
}
