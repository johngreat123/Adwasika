<?php
/**
 * Removes secrets and PII from anything written to logs (Section 11F C-11):
 *  - opaque tokens (pos_xx_ + 50 base62 chars) → "pos_xx_<selector>…"
 *  - Ghana phone numbers 233XXXXXXXXX / 0XXXXXXXXX → "233*****1234"
 *  - values under sensitive keys (password, pin, token, secret, authorization, …) → "[REDACTED]"
 *  - e-mail addresses → "a***@domain"
 */

declare(strict_types=1);

final class LogScrubber
{
    private const SENSITIVE_KEYS = [
        'password', 'new_password', 'current_password', 'pin', 'new_pin', 'token', 'access_token', 'refresh_token',
        'device_credential', 'secret', 'api_key', 'authorization', 'code', 'backup_code', 'otp', 'verifier',
        'pin_hash', 'password_hash', 'pin_kdf_hash', 'secret_enc', 'grace_payload', 'x-device-proof', 'signature',
        'captcha_token', 'challenge_token', 'override_token', 'webhook_secret', 'secret_key', 'client_secret',
    ];

    public static function scrub(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
            return $value === null ? null : '[REDACTED]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::scrub($v, is_string($k) ? $k : null);
            }
            return $out;
        }
        if (is_string($value)) {
            return self::scrubString($value);
        }
        return $value;
    }

    public static function scrubString(string $s): string
    {
        // Opaque tokens: keep prefix + selector only.
        $s = preg_replace_callback('/\b(pos_(?:at|rt|dv|ak|sa|ot))_([0-9A-Za-z]{12})[0-9A-Za-z]{38}\b/', static fn ($m) => $m[1] . '_' . $m[2] . '…', $s) ?? $s;
        // Bearer headers that are not our tokens.
        $s = preg_replace('/(Bearer\s+)[^\s"]+/i', '$1[REDACTED]', $s) ?? $s;
        // Phones.
        $s = preg_replace_callback('/\b(?:233|0)(\d{5})(\d{4})\b/', static fn ($m) => '233*****' . $m[2], $s) ?? $s;
        // E-mails.
        $s = preg_replace_callback('/\b([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*@([A-Za-z0-9.-]+\.[A-Za-z]{2,})\b/', static fn ($m) => $m[1] . '***@' . $m[2], $s) ?? $s;
        return $s;
    }

    public static function maskPhone(?string $phone): ?string
    {
        if ($phone === null || strlen($phone) < 4) {
            return $phone;
        }
        return '233*****' . substr($phone, -4);
    }
}
