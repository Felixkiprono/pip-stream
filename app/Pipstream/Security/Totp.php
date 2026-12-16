<?php

namespace App\Pipstream\Security;

/**
 * Time-based one-time passwords (RFC 6238, the codes Google Authenticator, 1Password, Authy
 * and Microsoft Authenticator show): HMAC-SHA1, 6 digits, 30-second steps.
 */
class Totp
{
    public const DIGITS = 6;

    public const PERIOD = 30;

    private const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new 160-bit secret, base32 (what the authenticator app stores). */
    public static function secret(): string
    {
        return self::base32(random_bytes(20));
    }

    public static function step(?int $time = null): int
    {
        return intdiv($time ?? now()->getTimestamp(), self::PERIOD);
    }

    public static function code(string $secret, int $step): string
    {
        $mac = hash_hmac('sha1', pack('J', $step), self::unbase32($secret), true);
        $o = ord($mac[19]) & 0x0F;
        $n = ((ord($mac[$o]) & 0x7F) << 24) | (ord($mac[$o + 1]) << 16) | (ord($mac[$o + 2]) << 8) | ord($mac[$o + 3]);

        return str_pad((string) ($n % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * The step a code matches, allowing one step of clock drift either way, or null.
     * Steps at or before $after are refused (a code works once).
     */
    public static function match(string $secret, #[\SensitiveParameter] string $code, ?int $after = null, ?int $time = null): ?int
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== self::DIGITS) {
            return null;
        }
        $now = self::step($time);
        foreach ([$now, $now - 1, $now + 1] as $s) {
            if (($after === null || $s > $after) && hash_equals(self::code($secret, $s), $code)) {
                return $s;
            }
        }

        return null;
    }

    /** otpauth:// link the authenticator app reads from the QR code. */
    public static function uri(string $secret, string $account, string $issuer = 'PipStream'): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account).'?'.http_build_query(
            ['secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => self::DIGITS, 'period' => self::PERIOD], '', '&', PHP_QUERY_RFC3986);
    }

    public static function base32(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::B32[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function unbase32(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[\s=-]/', '', $b32));
        $bits = '';
        foreach (str_split($b32) as $c) {
            $i = strpos(self::B32, $c);
            if ($i === false) {
                throw new \InvalidArgumentException('Not base32');
            }
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
