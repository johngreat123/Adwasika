<?php
/**
 * Step 6: plan limits on create endpoints (opts.limit = branches | warehouses | users) and
 * plan feature flags (opts.feature, Section 11C-10). NULL limit = unlimited.
 * Users count active/invited/suspended staff plus pending invitations.
 */

declare(strict_types=1);

final class PlanLimitMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $ctx = $req->auth;
        if ($ctx === null || $ctx->shopId === null || $ctx->type === 'admin') {
            return $next($req);
        }
        $feature = $req->route->opt('feature');
        if (is_string($feature) && !$ctx->hasFeature($feature)) {
            throw new ForbiddenException('Your plan does not include this feature. Upgrade to use it.', 'FEATURE_NOT_IN_PLAN', ['feature' => $feature]);
        }
        $limit = $req->route->opt('limit');
        if (is_string($limit)) {
            $usage = self::usage($ctx->shopId, (int) ($ctx->subscription['plan_id'] ?? 0));
            $u = $usage[$limit] ?? null;
            if ($u !== null && $u['max'] !== null && $u['used'] >= $u['max']) {
                throw new ForbiddenException("Your plan allows {$u['max']} {$limit}. Upgrade your plan to add more.", 'PLAN_LIMIT_REACHED',
                    ['limit' => $limit, 'max' => $u['max'], 'used' => $u['used']]);
            }
        }
        return $next($req);
    }

    /** @return array<string, array{used:int, max:?int}> */
    public static function usage(int $shopId, int $planId): array
    {
        $plan = DB::one('SELECT max_branches, max_warehouses, max_users FROM plans WHERE id = :p', ['p' => $planId]) ?? [];
        $t = new TenantRepository($shopId);
        $branches = (int) $t->value('SELECT COUNT(*) FROM branches WHERE shop_id = :shop_id AND deleted_at IS NULL AND is_active = 1');
        $warehouses = (int) $t->value("SELECT COUNT(*) FROM locations WHERE shop_id = :shop_id AND deleted_at IS NULL AND is_active = 1 AND type IN ('main_warehouse','branch_warehouse')");
        $users = (int) $t->value("SELECT COUNT(*) FROM users WHERE shop_id = :shop_id AND deleted_at IS NULL AND status IN ('active','invited','suspended')")
               + (int) $t->value('SELECT COUNT(*) FROM invitations WHERE shop_id = :shop_id AND active_marker = 1 AND expires_at > :now', ['now' => Clock::now()]);
        return [
            'branches'   => ['used' => $branches, 'max' => isset($plan['max_branches']) ? (int) $plan['max_branches'] : null],
            'warehouses' => ['used' => $warehouses, 'max' => isset($plan['max_warehouses']) ? (int) $plan['max_warehouses'] : null],
            'users'      => ['used' => $users, 'max' => isset($plan['max_users']) ? (int) $plan['max_users'] : null],
        ];
    }
}
