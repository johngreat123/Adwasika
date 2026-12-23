<?php
/**
 * Owner tools for sign-ins (Section 3A.9): list / revoke a user's grants, sign everyone out.
 */

declare(strict_types=1);

final class GrantController extends Controller
{
    public function userGrants(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $user = $this->tenant($req)->findOrFail('users', $req->paramInt('id'), 'User');
        $rows = self::activeGrantsFor($ctx->shopId(), (int) $user['id']);
        return $this->ok(array_map(static fn (array $g): array => self::present($g, $ctx->grantId), $rows));
    }

    public function revokeUserGrants(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $user = $this->tenant($req)->findOrFail('users', $req->paramInt('id'), 'User');
        $in = Validator::make($req->json(), ['reason' => 'nullable|string|max:255', 'client_type' => 'nullable|string|in:backoffice,pos']);
        if ((int) $user['id'] === $ctx->userId) {
            throw new UnprocessableException('Use "sign out all devices" for your own account.', 'USE_SIGNOUT_ALL');
        }
        $n = DB::transaction(static function () use ($ctx, $user, $in): int {
            $n = TokenService::revokeUserGrants($ctx->shopId(), (int) $user['id'], null, 'owner_revoked', $in['client_type']);
            AuditService::log($ctx, 'user.grants_revoke', 'user', (int) $user['id'], null, ['grants_revoked' => $n, 'client_type' => $in['client_type']], $in['reason']);
            return $n;
        });
        return $this->ok(['grants_revoked' => $n], $user['name'] . ' has been signed out');
    }

    public function revokeShopGrants(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = Validator::make($req->json(), ['reason' => 'required|string|min:3|max:255']);
        $n = DB::transaction(static function () use ($ctx, $in): int {
            $n = TokenService::revokeShopGrants($ctx->shopId(), $ctx->grantId, 'shop_signout');
            AuditService::log($ctx, 'shop.grants_revoke', 'shop', $ctx->shopId, null, ['grants_revoked' => $n], $in['reason']);
            return $n;
        });
        SecurityEventService::record('shop_signout_all', 'warning', ['shop_id' => $ctx->shopId, 'user_id' => $ctx->userId], ['grants_revoked' => $n]);
        return $this->ok(['grants_revoked' => $n], 'Everyone else has been signed out');
    }

    public static function activeGrantsFor(int $shopId, int $userId): array
    {
        return DB::all('SELECT g.*, d.name AS device_name, d.type AS device_type, d.platform, d.user_agent AS device_user_agent, l.name AS location_name
                          FROM auth_grants g
                     LEFT JOIN devices d ON d.id = g.device_id
                     LEFT JOIN locations l ON l.id = g.location_id
                         WHERE g.shop_id = :s AND g.user_id = :u AND g.revoked_at IS NULL AND g.absolute_expires_at > :now
                      ORDER BY COALESCE(g.last_used_at, g.created_at) DESC', ['s' => $shopId, 'u' => $userId, 'now' => Clock::now()]);
    }

    public static function present(array $g, ?int $currentGrantId): array
    {
        return [
            'id'                  => (int) $g['id'],
            'client_type'         => $g['client_type'],
            'auth_level'          => $g['auth_level'],
            'scopes'              => array_values(array_filter(explode(',', (string) $g['scopes']))),
            'device'              => $g['device_id'] === null ? null : [
                'id' => (int) $g['device_id'], 'name' => $g['device_name'] ?? null, 'type' => $g['device_type'] ?? null,
                'platform' => $g['platform'] ?? null, 'user_agent' => $g['device_user_agent'] ?? $g['user_agent'],
            ],
            'location'            => isset($g['location_id']) && $g['location_id'] !== null ? ['id' => (int) $g['location_id'], 'name' => $g['location_name'] ?? null] : null,
            'ip'                  => $g['ip'],
            'user_agent'          => $g['user_agent'],
            'created_at'          => Clock::iso($g['created_at']),
            'last_used_at'        => Clock::iso($g['last_used_at']),
            'absolute_expires_at' => Clock::iso($g['absolute_expires_at']),
            'impersonated'        => $g['impersonated_by'] !== null,
            'current'             => $currentGrantId !== null && (int) $g['id'] === $currentGrantId,
        ];
    }
}
