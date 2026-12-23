<?php
/** UUID v4 / v7 generation and validation. */

declare(strict_types=1);

final class Uuid
{
    public static function v4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return self::format($b);
    }

    /** Time-ordered UUID (v7): 48-bit unix ms + random. */
    public static function v7(): string
    {
        $ms = (int) floor(microtime(true) * 1000);
        $time = substr(pack('J', $ms), 2, 6);
        $b = $time . random_bytes(10);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x70);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return self::format($b);
    }

    public static function isValid(?string $s): bool
    {
        return is_string($s) && (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $s);
    }

    private static function format(string $b): string
    {
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }
}
