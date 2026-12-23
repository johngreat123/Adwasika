<?php
/**
 * Ghana phone numbers: stored as 233XXXXXXXXX, displayed as 0XX XXX XXXX.
 * Accepts 0XXXXXXXXX, 233XXXXXXXXX, +233 XX XXX XXXX, 9-digit local numbers.
 * Valid: mobile networks (MTN, Telecel, AT) and fixed lines (03X).
 */

declare(strict_types=1);

final class Phone
{
    public const MOBILE_PREFIXES = ['20', '23', '24', '25', '26', '27', '28', '50', '53', '54', '55', '56', '57', '59'];

    public static function normalize(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }
        $d = preg_replace('/\D/', '', $input) ?? '';
        if (str_starts_with($d, '00233')) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 10 && $d[0] === '0') {
            $d = '233' . substr($d, 1);
        } elseif (strlen($d) === 9 && $d[0] !== '0') {
            $d = '233' . $d;
        }
        if (!preg_match('/^233(\d{9})$/', $d, $m)) {
            return null;
        }
        $two = substr($m[1], 0, 2);
        if (!in_array($two, self::MOBILE_PREFIXES, true) && $m[1][0] !== '3') {
            return null;
        }
        return $d;
    }

    public static function isMobile(?string $normalized): bool
    {
        return $normalized !== null && strlen($normalized) === 12 && in_array(substr($normalized, 3, 2), self::MOBILE_PREFIXES, true);
    }

    /** MTN / Telecel / AT network from prefix (for MoMo defaults). */
    public static function network(?string $normalized): ?string
    {
        if (!self::isMobile($normalized)) {
            return null;
        }
        $p = substr($normalized, 3, 2);
        return match (true) {
            in_array($p, ['24', '25', '53', '54', '55', '59'], true) => 'mtn',
            in_array($p, ['20', '50'], true) => 'telecel',
            in_array($p, ['26', '27', '56', '57'], true) => 'at',
            default => null,
        };
    }

    public static function display(?string $normalized): ?string
    {
        if ($normalized === null || !preg_match('/^233(\d{2})(\d{3})(\d{4})$/', $normalized, $m)) {
            return $normalized;
        }
        return '0' . $m[1] . ' ' . $m[2] . ' ' . $m[3];
    }

    public static function mask(?string $normalized): ?string
    {
        return LogScrubber::maskPhone($normalized);
    }
}
