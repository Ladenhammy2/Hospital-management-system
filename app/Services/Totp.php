<?php

namespace App\Services;

/**
 * RFC 6238 TOTP (SHA-1, 30s step, 6 digits) — zero-dependency.
 * Used for administrator and finance-approver MFA.
 */
class Totp
{
    protected const PERIOD = 30;
    protected const DIGITS = 6;
    protected const ALGO = 'sha1';
    protected const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(int $bytes = 20): string
    {
        return static::base32Encode(random_bytes($bytes));
    }

    public static function verify(string $secret, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\s+/', '', $code);

        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $counter = intdiv(time(), static::PERIOD);

        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals(static::code($secret, $counter + $i), $code)) {
                return true;
            }
        }

        return false;
    }

    public static function code(string $secret, ?int $counter = null): string
    {
        $counter ??= intdiv(time(), static::PERIOD);

        $key = static::base32Decode($secret);
        $time = pack('N*', 0, $counter);
        $hmac = hash_hmac(static::ALGO, $time, $key, true);

        $offset = ord($hmac[strlen($hmac) - 1]) & 0x0F;
        $truncated = (unpack('N', substr($hmac, $offset, 4))[1] & 0x7FFFFFFF);

        return str_pad((string) ($truncated % (10 ** static::DIGITS)), static::DIGITS, '0', STR_PAD_LEFT);
    }

    /** otpauth:// URI for authenticator apps (manual entry / future QR). */
    public static function uri(string $secret, string $account, ?string $issuer = null): string
    {
        $issuer ??= config('security.mfa_issuer', 'Hospital');

        return 'otpauth://totp/'
            .rawurlencode($issuer).':'.rawurlencode($account)
            .'?secret='.$secret.'&issuer='.rawurlencode($issuer).'&digits='.static::DIGITS.'&period='.static::PERIOD;
    }

    protected static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';
        foreach (str_split($bits, 5) as $chunk) {
            $encoded .= static::BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $encoded;
    }

    protected static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $encoded));
        $flipped = array_flip(str_split(static::BASE32_ALPHABET));

        $bits = '';
        foreach (str_split($encoded) as $char) {
            $bits .= str_pad(decbin($flipped[$char]), 5, '0', STR_PAD_LEFT);
        }

        $decoded = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $decoded .= chr(bindec($byte));
            }
        }

        return $decoded;
    }
}
