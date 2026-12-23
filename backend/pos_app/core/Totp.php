<?php
/**
 * RFC 6238 TOTP (SHA-1, 30 s, 6 digits) — hand-written, no Composer (Section 11F C-4).
 * verify() returns the matched time step so callers can store it and refuse replays
 * (mfa_secrets.last_used_step).
 */

declare(strict_types=1);

final class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;

    public static function generateSecret(): string
    {
        return Base32::encode(random_bytes(20));
    }

    public static function code(string $secretB32, int $step): string
    {
        $key = Base32::decode($secretB32);
        $msg = pack('J', $step);
        $h = hash_hmac('sha1', $msg, $key, true);
        $o = ord($h[19]) & 0x0f;
        $bin = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string) ($bin % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function currentStep(): int
    {
        return intdiv(Clock::ts(), self::PERIOD);
    }

    /** Returns the matching step (±$window) or null. Steps ≤ $lastUsedStep are refused (replay). */
    public static function verify(string $secretB32, string $code, ?int $lastUsedStep = null, int $window = 1): ?int
    {
        $code = preg_replace('/\s/', '', $code) ?? '';
        if (!preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $now = self::currentStep();
        for ($i = -$window; $i <= $window; $i++) {
            $step = $now + $i;
            if ($lastUsedStep !== null && $step <= $lastUsedStep) {
                continue;
            }
            if (hash_equals(self::code($secretB32, $step), $code)) {
                return $step;
            }
        }
        return null;
    }

    public static function uri(string $issuer, string $account, string $secretB32): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
            . '?secret=' . $secretB32 . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    /** 10 backup codes like "4KQ7-M2XP". Stored as sha256 of the normalised code. */
    public static function backupCodes(int $n = 10): array
    {
        $codes = [];
        for ($i = 0; $i < $n; $i++) {
            $raw = substr(Base32::encode(random_bytes(5)), 0, 8);
            $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
        }
        return $codes;
    }

    public static function hashBackupCode(string $code): string
    {
        return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? ''));
    }
}
