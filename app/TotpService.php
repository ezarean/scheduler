<?php
declare(strict_types=1);

/**
 * Time-based one-time passwords (RFC 6238 / RFC 4226): SHA-1, 6 digits, 30 seconds.
 * These are the settings every authenticator app supports (Google Authenticator,
 * Apple Passwords, Authy, 1Password, Microsoft Authenticator...).
 *
 * Only the algorithm lives here; accounts, throttling and recovery codes are in TwoFactor.
 */
final class TotpService
{
    public const PERIOD = 30;
    public const DIGITS = 6;
    /** Accept one step before and after, for phones whose clock is slightly off. */
    private const WINDOW = 1;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** New random secret: 160 bits, as RFC 4226 recommends → 32 Base32 characters. */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /** The code for one 30-second step. */
    public static function code(string $secret, int $step): string
    {
        $hash   = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;
        return str_pad((string) ($number % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Check a code. Returns the matching time step (store it: a code must not work twice) or null.
     * Every candidate is compared in constant time, and all of them are always compared.
     */
    public static function verify(string $secret, string $code, ?int $now = null): ?int
    {
        if (!preg_match('/^\d{6}$/', $code) || self::base32Decode($secret) === '') {
            return null;
        }
        $step  = intdiv($now ?? time(), self::PERIOD);
        $match = null;
        for ($i = -self::WINDOW; $i <= self::WINDOW; $i++) {
            if (hash_equals(self::code($secret, $step + $i), $code)) {
                $match = $step + $i;
            }
        }
        return $match;
    }

    /** otpauth:// address for the QR code. */
    public static function uri(string $secret, string $account, string $issuer): string
    {
        $issuer = trim(str_replace(':', ' ', $issuer)) ?: 'Scheduler';
        $issuer = mb_substr($issuer, 0, 40);
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
            . '?' . http_build_query(['secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => self::DIGITS, 'period' => self::PERIOD], '', '&', PHP_QUERY_RFC3986);
    }

    public static function base32Encode(string $bytes): string
    {
        $out = '';
        $buffer = $bits = 0;
        foreach (str_split($bytes) as $char) {
            $buffer = ($buffer << 8) | ord($char);
            $bits  += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out  .= self::ALPHABET[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }
        return $bits > 0 ? $out . self::ALPHABET[($buffer << (5 - $bits)) & 31] : $out;
    }

    /** Returns '' for anything that is not Base32. */
    public static function base32Decode(string $text): string
    {
        $text = rtrim(strtoupper(str_replace([' ', '-'], '', $text)), '=');
        $out  = '';
        $buffer = $bits = 0;
        for ($i = 0, $n = strlen($text); $i < $n; $i++) {
            $value = strpos(self::ALPHABET, $text[$i]);
            if ($value === false) {
                return '';
            }
            $buffer = ($buffer << 5) | $value;
            $bits  += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out  .= chr(($buffer >> $bits) & 255);
                $buffer &= (1 << $bits) - 1;
            }
        }
        return $out;
    }
}
