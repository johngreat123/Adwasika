<?php
/** Tiny assertion helper for smoke scripts. */

declare(strict_types=1);

final class Smoke
{
    public static int $pass = 0;
    public static int $fail = 0;

    public static function check(string $label, bool $ok, mixed $detail = null): void
    {
        if ($ok) {
            self::$pass++;
            echo "  PASS  $label\n";
            return;
        }
        self::$fail++;
        echo "  FAIL  $label\n";
        if ($detail !== null) {
            echo '        ' . substr(is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_SLASHES), 0, 1200) . "\n";
        }
    }

    public static function status(string $label, array $r, int $expect, ?string $code = null): void
    {
        $ok = $r['status'] === $expect && ($code === null || ($r['body']['code'] ?? null) === $code);
        self::check("$label → $expect" . ($code ? " $code" : ''), $ok, $r['raw'] ?? $r);
    }

    public static function finish(): never
    {
        echo "\n" . self::$pass . ' passed, ' . self::$fail . " failed\n";
        exit(self::$fail === 0 ? 0 : 1);
    }
}
