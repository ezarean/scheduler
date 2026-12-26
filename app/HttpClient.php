<?php
declare(strict_types=1);

/**
 * Minimal outbound HTTP client with SSRF protection, used for external
 * calendar feeds, webhooks and Telegram.
 *
 *  - Only http(s); webcal:// and webcals:// become https://
 *  - No credentials in URLs, ports 80/443 only, no internal host names
 *  - Every resolved IP must be public (no loopback, private, link-local,
 *    CGNAT, multicast or reserved ranges, IPv4 or IPv6)
 *  - The connection is pinned to the validated IP (defeats DNS rebinding)
 *  - Redirects are followed manually (max 3) and re-validated each hop
 *  - Hard timeout and response size limit
 *
 * config.php 'dev_allow_private_urls' => true disables the IP checks for
 * local development ONLY. Never enable it on a live site.
 */
final class HttpClient
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    private const UA = 'SchedulerBot/3.3 (+self-hosted booking; calendar sync)';

    /**
     * Normalize + validate a URL for outbound use. Returns the https/http URL.
     * @throws InvalidArgumentException with a user-friendly message
     */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7F]/', $url)) {
            throw new InvalidArgumentException('Enter a valid URL (no spaces).');
        }
        $url = preg_replace('#^webcals?://#i', 'https://', $url) ?? $url;
        $p = parse_url($url);
        if ($p === false || empty($p['scheme']) || empty($p['host'])) {
            throw new InvalidArgumentException('Enter a full URL starting with https:// (or webcal://).');
        }
        $scheme = strtolower($p['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only http://, https:// and webcal:// addresses are allowed.');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            throw new InvalidArgumentException('URLs with a username or password are not allowed.');
        }
        $host = strtolower(rtrim($p['host'], '.'));
        $dev  = (bool) config('dev_allow_private_urls', false);
        if (isset($p['port']) && !in_array((int) $p['port'], [80, 443], true) && !$dev) {
            throw new InvalidArgumentException('Only the standard ports 80 and 443 are allowed.');
        }
        if (!$dev) {
            $bare = trim($host, '[]');
            if (filter_var($bare, FILTER_VALIDATE_IP)) {
                if (!self::isPublicIp($bare)) {
                    throw new InvalidArgumentException('Private or local network addresses are not allowed.');
                }
            } elseif (!str_contains($host, '.') || preg_match('/(^|\.)(localhost|local|internal|intranet|lan|home|corp|localdomain|home\.arpa)$/', $host)) {
                throw new InvalidArgumentException('Internal host names are not allowed.');
            }
        }
        return $url;
    }

    /** Public, routable unicast address? (IPv4 + IPv6) */
    public static function isPublicIp(string $ip): bool
    {
        $bin = @inet_pton(trim($ip, '[]'));
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 16) {
            // IPv4 written as IPv6 (::ffff:127.0.0.1 or ::ffff:7f00:1): judge the IPv4 address.
            if (str_starts_with($bin, str_repeat("\0", 10) . "\xFF\xFF")) {
                $bin = substr($bin, 12);
            } else {
                // Only 2000::/3 is public. That alone excludes ::1, link-local, ULA, multicast and NAT64.
                // Not allowed inside it: 2001::/23 (Teredo...), 2001:db8::/32, 2002::/16 (6to4: hides an IPv4), 3fff::/20.
                $hex = bin2hex($bin);
                return (ord($bin[0]) & 0xE0) === 0x20
                    && !preg_match('/^(2001(0[01]|0db8)|2002|3fff0)/', $hex);
            }
        }
        $n = (int) ip2long((string) inet_ntop($bin));
        foreach ([['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12],
                  ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
                  ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4]] as [$net, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($n & $mask) === (ip2long($net) & $mask)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Resolve a host and return one safe IP (every address must be public).
     * @throws RuntimeException
     */
    public static function resolveSafe(string $host): string
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!self::isPublicIp($host) && !config('dev_allow_private_urls', false)) {
                throw new RuntimeException('Private or local network addresses are not allowed.');
            }
            return $host;
        }
        $ips = @gethostbynamel($host) ?: [];
        if (function_exists('dns_get_record')) {
            foreach ((array) @dns_get_record($host, DNS_AAAA) as $r) {
                if (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if (!$ips) {
            throw new RuntimeException("The server name {$host} could not be found (DNS).");
        }
        if (!config('dev_allow_private_urls', false)) {
            foreach ($ips as $ip) {
                if (!self::isPublicIp($ip)) {
                    throw new RuntimeException('This address points to a private or local network, which is not allowed.');
                }
            }
        }
        // Prefer IPv4 (most shared hosts lack IPv6 egress).
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $ip;
            }
        }
        return $ips[0];
    }

    /**
     * Perform a request. Returns ['status' => int, 'body' => string, 'headers' => array, 'url' => final URL].
     * @throws RuntimeException|InvalidArgumentException
     */
    public static function request(string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 15, int $maxBytes = self::MAX_BYTES): array
    {
        $url = self::normalizeUrl($url);
        for ($hop = 0; $hop <= 3; $hop++) {
            $res = self::once($method, $url, $body, $headers, $timeout, $maxBytes);
            if ($res['status'] >= 300 && $res['status'] < 400 && !empty($res['headers']['location'])) {
                $next = self::normalizeUrl(self::absolute($url, $res['headers']['location']));
                if (stripos($url, 'https://') === 0 && stripos($next, 'https://') !== 0) {
                    throw new RuntimeException('The server redirects from https to an unencrypted address.');
                }
                $url = $next;
                if ($res['status'] === 303 || (in_array($res['status'], [301, 302], true) && $method !== 'GET')) {
                    $method = 'GET';
                    $body = null;
                }
                continue;
            }
            $res['url'] = $url;
            return $res;
        }
        throw new RuntimeException('Too many redirects.');
    }

    /**
     * One request, no redirects followed: for provider APIs that send credentials,
     * so an Authorization header can never travel to another server.
     */
    public static function raw(string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 15, int $maxBytes = self::MAX_BYTES): array
    {
        return self::once($method, self::normalizeUrl($url), $body, $headers, $timeout, $maxBytes);
    }

    public static function get(string $url, int $timeout = 15, int $maxBytes = self::MAX_BYTES): array
    {
        return self::request('GET', $url, null, ['Accept: text/calendar, text/plain;q=0.9, */*;q=0.5'], $timeout, $maxBytes);
    }

    public static function postJson(string $url, array $payload, int $timeout = 6): array
    {
        return self::request('POST', $url, (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ['Content-Type: application/json'], $timeout, 256 * 1024);
    }

    // -----------------------------------------------------------------

    private static function once(string $method, string $url, ?string $body, array $headers, int $timeout, int $maxBytes): array
    {
        $p    = parse_url($url);
        $host = trim(strtolower((string) $p['host']), '[]');
        $port = (int) ($p['port'] ?? (strtolower((string) $p['scheme']) === 'https' ? 443 : 80));
        $ip   = self::resolveSafe($host);

        return function_exists('curl_init')
            ? self::viaCurl($method, $url, $host, $port, $ip, $body, $headers, $timeout, $maxBytes)
            : self::viaStream($method, $url, $host, $port, $ip, $body, $headers, $timeout, $maxBytes);
    }

    private static function viaCurl(string $method, string $url, string $host, int $port, string $ip, ?string $body, array $headers, int $timeout, int $maxBytes): array
    {
        $ch = curl_init($url);
        $buf = '';
        $respHeaders = [];
        $tooBig = false;
        // Pin the connection to the IP we validated (no DNS rebinding between check and fetch).
        // IP literals need no pinning: curl does not resolve them.
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false) {
            curl_setopt($ch, CURLOPT_RESOLVE, [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]);
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST   => $method,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_PROXY           => '',   // a proxy from the environment would resolve the name itself
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT  => min(8, $timeout),
            CURLOPT_TIMEOUT         => $timeout,
            CURLOPT_USERAGENT       => self::UA,
            CURLOPT_HTTPHEADER      => $headers,
            CURLOPT_ENCODING        => '',
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_HEADERFUNCTION  => static function ($ch, string $line) use (&$respHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION   => static function ($ch, string $chunk) use (&$buf, &$tooBig, $maxBytes): int {
                if (strlen($buf) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;
                    return 0; // abort transfer
                }
                $buf .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok     = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno  = curl_errno($ch);
        $err    = curl_error($ch);
        curl_close($ch);

        if ($tooBig) {
            throw new RuntimeException('The response is larger than ' . (int) ($maxBytes / 1048576) . ' MB.');
        }
        if ($ok === false) {
            throw new RuntimeException(match (true) {
                $errno === 28 => 'The server did not answer in time (timeout).',
                $errno === 60 || $errno === 35 => 'Secure connection failed (SSL certificate problem).',
                $errno === 7 => 'Could not connect to the server.',
                default => 'Network error: ' . $err,
            });
        }
        return ['status' => $status, 'body' => $buf, 'headers' => $respHeaders];
    }

    /** Fallback when cURL is unavailable: plain streams pinned to the IP. */
    private static function viaStream(string $method, string $url, string $host, int $port, string $ip, ?string $body, array $headers, int $timeout, int $maxBytes): array
    {
        $p      = parse_url($url);
        $https  = strtolower((string) $p['scheme']) === 'https';
        $path   = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
        $target = ($https ? 'ssl://' : 'tcp://') . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;
        $ctx    = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => true, 'verify_peer_name' => true]]);
        $errno  = 0;
        $errstr = '';
        $fp = @stream_socket_client($target, $errno, $errstr, min(8, $timeout), STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new RuntimeException('Could not connect to the server: ' . $errstr);
        }
        stream_set_timeout($fp, $timeout);
        $req = "{$method} {$path} HTTP/1.0\r\nHost: {$host}\r\nUser-Agent: " . self::UA . "\r\nConnection: close\r\n";
        foreach ($headers as $h) {
            $req .= str_replace(["\r", "\n"], '', $h) . "\r\n";
        }
        if ($body !== null) {
            $req .= 'Content-Length: ' . strlen($body) . "\r\n";
        }
        fwrite($fp, $req . "\r\n" . ($body ?? ''));
        $raw = '';
        $deadline = time() + $timeout;
        while (!feof($fp)) {
            $chunk = fread($fp, 65536);
            if ($chunk === false || time() > $deadline) {
                fclose($fp);
                throw new RuntimeException('The server did not answer in time (timeout).');
            }
            $raw .= $chunk;
            if (strlen($raw) > $maxBytes + 65536) {
                fclose($fp);
                throw new RuntimeException('The response is larger than ' . (int) ($maxBytes / 1048576) . ' MB.');
            }
        }
        fclose($fp);
        [$head, $bodyOut] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        preg_match('#^HTTP/\S+\s+(\d{3})#', (string) array_shift($lines), $m);
        $respHeaders = [];
        foreach ($lines as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $respHeaders[strtolower(trim($k))] = trim($v);
            }
        }
        return ['status' => (int) ($m[1] ?? 0), 'body' => $bodyOut, 'headers' => $respHeaders];
    }

    private static function absolute(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location)) {
            return $location;
        }
        $p = parse_url($base);
        $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '//')) {
            return $p['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = rtrim(dirname($p['path'] ?? '/'), '/');
        return $origin . $dir . '/' . $location;
    }
}
