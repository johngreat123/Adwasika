<?php
/**
 * JSON helpers.
 * canonical(): keys of every object sorted (byte order), no whitespace, unescaped
 * slashes and Unicode. Used for request hashes, audit row hashes and override action
 * hashes. The JS twin is frontend/src/utils/canonicalJson.js. Money and quantities are
 * always strings in hashed payloads, so number formatting can never differ.
 */

declare(strict_types=1);

final class Json
{
    public const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public static function encode(mixed $value): string
    {
        return json_encode($value, self::FLAGS);
    }

    public static function decode(?string $json, bool $assoc = true): mixed
    {
        if ($json === null || $json === '') {
            return null;
        }
        return json_decode($json, $assoc, 512, JSON_THROW_ON_ERROR);
    }

    /** Decode or return $default on invalid JSON (for stored settings). */
    public static function tryDecode(?string $json, mixed $default = null): mixed
    {
        if ($json === null || $json === '') {
            return $default;
        }
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $default;
        }
    }

    public static function canonical(mixed $value): string
    {
        return json_encode(self::sortKeys($value), self::FLAGS);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
            if ($value === []) {
                return new stdClass();
            }
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map([self::class, 'sortKeys'], $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $k => $v) {
            $value[$k] = self::sortKeys($v);
        }
        return $value;
    }
}
