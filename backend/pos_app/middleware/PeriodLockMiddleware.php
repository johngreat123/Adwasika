<?php
/**
 * Period lock (Section 11E): no writes dated inside a locked month.
 * Routes declare the date field with opts.period = 'body:<field>'; services that date
 * records themselves call PeriodLockMiddleware::assertOpen() directly.
 */

declare(strict_types=1);

final class PeriodLockMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $rule = $req->route->opt('period');
        $ctx = $req->auth;
        if (is_string($rule) && $ctx !== null && $ctx->shopId !== null) {
            [, $field] = array_pad(explode(':', $rule, 2), 2, '');
            $date = $req->json()[$field] ?? null;
            if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
                self::assertOpen($ctx->shopId, substr($date, 0, 10));
            }
        }
        return $next($req);
    }

    public static function assertOpen(int $shopId, string $date): void
    {
        $period = substr($date, 0, 7);
        $locked = DB::value("SELECT 1 FROM period_locks WHERE shop_id = :s AND period = :p AND status = 'locked'", ['s' => $shopId, 'p' => $period]);
        if ($locked) {
            throw new UnprocessableException("The period $period is locked. Date the correction in the current period.", 'PERIOD_LOCKED', ['period' => $period]);
        }
    }
}
