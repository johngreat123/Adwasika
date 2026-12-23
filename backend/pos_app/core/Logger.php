<?php
/**
 * Structured JSON-lines logger (Section 11C-3).
 * Each line: ts, level, msg, request_id, shop_id, user_id, route, + context. PII is scrubbed.
 * Files rotate by date: storage/logs/app-YYYY-MM-DD.log, slow-YYYY-MM-DD.log, access-YYYY-MM-DD.log.
 */

declare(strict_types=1);

final class Logger
{
    private static array $context = [];

    public static function setContext(array $ctx): void
    {
        self::$context = array_merge(self::$context, $ctx);
    }

    public static function context(): array
    {
        return self::$context;
    }

    public static function resetContext(): void
    {
        self::$context = [];
    }

    public static function info(string $msg, array $ctx = []): void
    {
        self::write('app', 'info', $msg, $ctx);
    }

    public static function warning(string $msg, array $ctx = []): void
    {
        self::write('app', 'warning', $msg, $ctx);
    }

    public static function error(string $msg, array $ctx = []): void
    {
        self::write('app', 'error', $msg, $ctx);
    }

    public static function exception(Throwable $e, array $ctx = []): void
    {
        self::write('app', 'error', 'exception', $ctx + [
            'class'   => get_class($e),
            'error'   => $e->getMessage(),
            'file'    => basename($e->getFile()) . ':' . $e->getLine(),
            'trace'   => array_slice(explode("\n", $e->getTraceAsString()), 0, 12),
        ]);
    }

    public static function access(array $ctx): void
    {
        self::write('access', 'info', 'request', $ctx);
    }

    public static function slowQuery(string $sql, float $ms): void
    {
        self::write('slow', 'warning', 'slow_query', ['ms' => round($ms, 1), 'sql' => preg_replace('/\s+/', ' ', substr($sql, 0, 2000))]);
    }

    private static function write(string $channel, string $level, string $msg, array $ctx): void
    {
        $line = ['ts' => gmdate('Y-m-d\TH:i:s') . sprintf('.%03dZ', (int) (fmod(microtime(true), 1) * 1000)), 'level' => $level, 'msg' => $msg]
            + self::$context + $ctx;
        $line = LogScrubber::scrub($line);
        $dir = (string) Config::get('app.log_path', POS_APP_ROOT . '/storage/logs');
        try {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            @file_put_contents($dir . '/' . $channel . '-' . gmdate('Y-m-d') . '.log', $json . "\n", FILE_APPEND | LOCK_EX);
        } catch (Throwable) {
            error_log('POS logger failed: ' . $msg);
        }
    }
}
