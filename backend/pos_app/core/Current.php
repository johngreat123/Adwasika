<?php
/**
 * The request being served (for audit rows, logs and security events that need
 * request_id / ip / user agent without passing the Request everywhere).
 * CLI/cron runs have no request: ip/ua are null and request_id is the job run id.
 */

declare(strict_types=1);

final class Current
{
    private static ?Request $request = null;
    private static string $cliRequestId = '';

    public static function set(?Request $r): void
    {
        self::$request = $r;
    }

    public static function request(): ?Request
    {
        return self::$request;
    }

    public static function setCliRequestId(string $id): void
    {
        self::$cliRequestId = $id;
    }

    public static function requestId(): ?string
    {
        if (self::$request !== null) {
            return self::$request->requestId;
        }
        return self::$cliRequestId !== '' ? self::$cliRequestId : null;
    }

    public static function ip(): ?string
    {
        return self::$request?->ip;
    }

    public static function userAgent(): ?string
    {
        return self::$request?->userAgent();
    }

    public static function auth(): ?AuthContext
    {
        return self::$request?->auth;
    }
}
