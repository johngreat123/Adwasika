<?php
/**
 * Step 3 (Section 3 / 4.2-5): subscription must be active, in trial or in grace.
 * Otherwise 402 {code: SUBSCRIPTION_EXPIRED}. Exceptions:
 *   opts.sub = 'exempt'   → billing / renewal / me / sign-out always work
 *   opts.sub = 'readonly' → read-only export endpoints keep working (GET only)
 * Data is never deleted.
 */

declare(strict_types=1);

final class SubscriptionMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $ctx = $req->auth;
        if ($ctx === null || $ctx->type === 'admin' || $ctx->shopId === null) {
            return $next($req);
        }
        $rule = $req->route->opt('sub');
        if ($rule === 'exempt') {
            return $next($req);
        }
        if (($ctx->shop['status'] ?? 'active') === 'pending') {
            throw new ForbiddenException('Your shop is awaiting approval.', 'SHOP_PENDING_APPROVAL');
        }
        if (SubscriptionState::isUsable($ctx->subscription)) {
            return $next($req);
        }
        if ($rule === 'readonly' && $req->method === 'GET') {
            return $next($req);
        }
        $status = SubscriptionState::effective($ctx->subscription ?: null);
        throw new PaymentRequiredException(
            $status === 'suspended' ? 'Your subscription is suspended. Please contact support or renew.' : 'Your subscription has expired. Please renew to continue.',
            'SUBSCRIPTION_EXPIRED',
            ['subscription_status' => $status, 'renew_url' => '/renew']
        );
    }
}
