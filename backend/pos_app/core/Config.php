<?php
/**
 * Read-only configuration store (config/config.php returns an array).
 * In production the app refuses to boot with placeholder secrets or debug on.
 */

declare(strict_types=1);

final class Config
{
    private static array $data = [];
    private static bool $loaded = false;

    public static function load(string $file): void
    {
        if (!is_file($file)) {
            throw new RuntimeException('Missing config file. Copy config/config.php.example to config/config.php.');
        }
        $data = require $file;
        if (!is_array($data)) {
            throw new RuntimeException('config.php must return an array.');
        }
        self::$data = $data;
        self::$loaded = true;
        if (self::isProduction()) {
            self::assertProductionSafe();
        }
    }

    /** Test helper / CLI override. */
    public static function set(string $path, mixed $value): void
    {
        $ref = &self::$data;
        foreach (explode('.', $path) as $part) {
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = [];
            }
            $ref = &$ref[$part];
        }
        $ref = $value;
    }

    public static function get(string $path, mixed $default = null): mixed
    {
        $ref = self::$data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($ref) || !array_key_exists($part, $ref)) {
                return $default;
            }
            $ref = $ref[$part];
        }
        return $ref;
    }

    public static function isLoaded(): bool
    {
        return self::$loaded;
    }

    public static function isProduction(): bool
    {
        return (self::$data['app']['env'] ?? 'production') === 'production';
    }

    public static function debug(): bool
    {
        return !self::isProduction() && (bool) (self::$data['app']['debug'] ?? false);
    }

    private static function assertProductionSafe(): void
    {
        $problems = [];
        if (!empty(self::$data['app']['debug'])) {
            $problems[] = 'app.debug must be false in production';
        }
        $walk = static function (array $node, string $prefix) use (&$walk, &$problems): void {
            foreach ($node as $k => $v) {
                $path = $prefix === '' ? (string) $k : $prefix . '.' . $k;
                if (is_array($v)) {
                    $walk($v, $path);
                } elseif (is_string($v) && str_contains($v, 'CHANGE_ME')) {
                    // Optional integrations that are disabled may keep placeholders.
                    if (str_starts_with($path, 'payments.mock.') && empty(self::$data['payments']['mock']['enabled'])) {
                        continue;
                    }
                    $problems[] = $path . ' still contains CHANGE_ME';
                }
            }
        };
        $walk(self::$data, '');
        foreach (['secretbox_keys', 'receipt_hmac_keys'] as $group) {
            foreach ((array) (self::$data['crypto'][$group] ?? []) as $id => $b64) {
                $raw = base64_decode((string) $b64, true);
                if ($raw === false || strlen($raw) !== 32) {
                    $problems[] = "crypto.$group.$id must be 32 bytes, base64";
                }
            }
        }
        if ($problems) {
            error_log('POS config refused: ' . implode('; ', $problems));
            throw new RuntimeException('Configuration is not production-safe: ' . implode('; ', $problems));
        }
    }
}
