<?php
/**
 * Time source. Africa/Accra = UTC+0 with no DST, so DATETIME values are both local and UTC.
 * Tests may freeze the clock with Clock::freeze().
 */

declare(strict_types=1);

final class Clock
{
    private static ?int $frozen = null;

    public static function ts(): int
    {
        return self::$frozen ?? time();
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s', self::ts());
    }

    public static function today(): string
    {
        return gmdate('Y-m-d', self::ts());
    }

    public static function plus(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', self::ts() + $seconds);
    }

    public static function toTs(?string $datetime): ?int
    {
        if ($datetime === null || $datetime === '') {
            return null;
        }
        $t = strtotime($datetime . ' UTC');
        return $t === false ? null : $t;
    }

    public static function isPast(?string $datetime): bool
    {
        $t = self::toTs($datetime);
        return $t !== null && $t <= self::ts();
    }

    public static function isFuture(?string $datetime): bool
    {
        $t = self::toTs($datetime);
        return $t !== null && $t > self::ts();
    }

    public static function iso(?string $datetime): ?string
    {
        $t = self::toTs($datetime);
        return $t === null ? null : gmdate('Y-m-d\TH:i:s\Z', $t);
    }

    public static function freeze(?int $ts): void
    {
        self::$frozen = $ts;
    }
}
