<?php
/**
 * DB-backed rate limiter (rate_limits table) — no APCu/Redis required.
 *
 * hit()      fixed-window counter: bucket + identifier + window_start; over the limit → 429.
 * failure()  progressive delay (Section 3A.8 / 11F A-3): after 3 failures the identifier is
 *            blocked for 2^(n-3) seconds (capped at 15 min). No hard lockout.
 * Identifiers are stored as keyed pseudonyms (HMAC), never raw IPs or e-mails.
 */

declare(strict_types=1);

final class RateLimiter
{
    private const FAIL_WINDOW = 86400;
    private const MAX_DELAY = 900;

    /** Apply a configured limit (config rate_limits.<key>). */
    public static function hit(string $configKey, string $identifier, int $cost = 1): void
    {
        $cfg = Config::get('rate_limits.' . $configKey);
        if (!is_array($cfg)) {
            return;
        }
        self::hitCustom($configKey, $identifier, (int) $cfg['limit'], (int) $cfg['window'], $cost);
    }

    public static function hitCustom(string $bucket, string $identifier, int $limit, int $window, int $cost = 1): void
    {
        $id = Crypto::pseudonym($bucket . '|' . $identifier);
        $ts = Clock::ts();
        $start = gmdate('Y-m-d H:i:s', $ts - ($ts % $window));
        DB::exec('INSERT INTO rate_limits (bucket, identifier, window_start, hits) VALUES (:b, :i, :w, :c)
                  ON DUPLICATE KEY UPDATE hits = hits + :c2', ['b' => $bucket, 'i' => $id, 'w' => $start, 'c' => $cost, 'c2' => $cost]);
        $hits = (int) DB::value('SELECT hits FROM rate_limits WHERE bucket = :b AND identifier = :i AND window_start = :w',
            ['b' => $bucket, 'i' => $id, 'w' => $start]);
        if ($hits > $limit) {
            $retry = $window - ($ts % $window);
            throw new RateLimitException($retry);
        }
    }

    /** Throws 429 while the identifier is inside a progressive-delay block. */
    public static function assertNotBlocked(string $bucket, string $identifier): void
    {
        $row = self::failRow($bucket, $identifier);
        if ($row && $row['blocked_until'] !== null && Clock::isFuture($row['blocked_until'])) {
            $wait = (int) Clock::toTs($row['blocked_until']) - Clock::ts();
            throw new RateLimitException($wait, 'Too many failed attempts. Please wait ' . self::humanWait($wait) . ' and try again.',
                'TOO_MANY_ATTEMPTS', ['captcha_required' => Captcha::requiredAfter((int) $row['failures'])]);
        }
    }

    /** Record a failure; returns the failure count in the current day window. */
    public static function failure(string $bucket, string $identifier, int $freeAttempts = 3): int
    {
        $id = Crypto::pseudonym('fail:' . $bucket . '|' . $identifier);
        $start = self::failWindowStart();
        DB::exec('INSERT INTO rate_limits (bucket, identifier, window_start, hits, failures) VALUES (:b, :i, :w, 1, 1)
                  ON DUPLICATE KEY UPDATE failures = failures + 1, hits = hits + 1',
            ['b' => 'fail:' . $bucket, 'i' => $id, 'w' => $start]);
        $failures = (int) DB::value('SELECT failures FROM rate_limits WHERE bucket = :b AND identifier = :i AND window_start = :w',
            ['b' => 'fail:' . $bucket, 'i' => $id, 'w' => $start]);
        if ($failures >= $freeAttempts) {
            $delay = min(self::MAX_DELAY, 2 ** min(20, $failures - $freeAttempts));
            DB::exec('UPDATE rate_limits SET blocked_until = :u WHERE bucket = :b AND identifier = :i AND window_start = :w',
                ['u' => Clock::plus($delay), 'b' => 'fail:' . $bucket, 'i' => $id, 'w' => $start]);
        }
        return $failures;
    }

    public static function failures(string $bucket, string $identifier): int
    {
        $row = self::failRow($bucket, $identifier);
        return $row ? (int) $row['failures'] : 0;
    }

    public static function clear(string $bucket, string $identifier): void
    {
        DB::exec('DELETE FROM rate_limits WHERE bucket = :b AND identifier = :i',
            ['b' => 'fail:' . $bucket, 'i' => Crypto::pseudonym('fail:' . $bucket . '|' . $identifier)]);
    }

    private static function failRow(string $bucket, string $identifier): ?array
    {
        return DB::one('SELECT failures, blocked_until FROM rate_limits WHERE bucket = :b AND identifier = :i AND window_start = :w',
            ['b' => 'fail:' . $bucket, 'i' => Crypto::pseudonym('fail:' . $bucket . '|' . $identifier), 'w' => self::failWindowStart()]);
    }

    private static function failWindowStart(): string
    {
        $ts = Clock::ts();
        return gmdate('Y-m-d H:i:s', $ts - ($ts % self::FAIL_WINDOW));
    }

    private static function humanWait(int $s): string
    {
        return $s < 60 ? $s . ' seconds' : (int) ceil($s / 60) . ' minutes';
    }
}
