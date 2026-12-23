<?php
/**
 * Base62 helpers for opaque tokens (Section 3A.2).
 * random() draws uniformly from the 62-char alphabet with rejection sampling over
 * random_bytes(), so there is no modulo bias.
 */

declare(strict_types=1);

final class Base62
{
    public const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public static function random(int $length): string
    {
        $out = '';
        while (strlen($out) < $length) {
            $bytes = random_bytes($length * 2);
            for ($i = 0, $n = strlen($bytes); $i < $n && strlen($out) < $length; $i++) {
                $b = ord($bytes[$i]);
                if ($b < 248) {             // 248 = 62 * 4 → uniform
                    $out .= self::ALPHABET[$b % 62];
                }
            }
        }
        return $out;
    }

    /** Fixed-width base62 of a non-negative integer (left-padded with '0'). */
    public static function encodeInt(int $n, int $width): string
    {
        if ($n < 0) {
            throw new InvalidArgumentException('negative');
        }
        $s = '';
        do {
            $s = self::ALPHABET[$n % 62] . $s;
            $n = intdiv($n, 62);
        } while ($n > 0);
        return str_pad($s, $width, '0', STR_PAD_LEFT);
    }
}
