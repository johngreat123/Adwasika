<?php
/**
 * Per-IP limit for public endpoints that declare opts.rate (login, register, public
 * receipts, client errors …), applied BEFORE authentication. Authenticated mutations get
 * a per-user and per-shop limit in AuthMiddleware.
 */

declare(strict_types=1);

final class RateLimitMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $key = $req->route?->opt('rate');
        if (is_string($key) && $key !== '') {
            RateLimiter::hit($key, $req->ip);
        }
        return $next($req);
    }
}
