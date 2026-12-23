<?php
/**
 * Step 1–2 of the chain (Section 3 / 3A.10):
 *   format + checksum → selector lookup (ONE query joining token, grant, user, role, shop,
 *   subscription, device, device key, admin) → constant-time verifier compare →
 *   not expired / not revoked → grant active → user active, shop not suspended.
 * Then permissions and location scope are loaded LIVE (role change / worker transfer /
 * suspension apply on the very next request).
 *
 * Modes (route opts.auth): tenant | admin | device | optional | public | refresh
 */

declare(strict_types=1);

final class AuthMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $mode = $req->route->authMode();
        if ($mode === 'public' || $mode === 'refresh') {
            return $next($req);
        }
        $token = $req->bearer();
        if ($token === null) {
            if ($mode === 'optional') {
                return $next($req);
            }
            throw new UnauthorizedException('Please sign in.', 'UNAUTHENTICATED');
        }
        $parsed = TokenService::parse($token);
        if ($parsed === null) {
            if ($mode === 'optional') {
                return $next($req);
            }
            throw new UnauthorizedException('Invalid or expired sign-in. Please sign in again.', 'INVALID_TOKEN');
        }
        Logger::setContext(['token' => TokenService::mask($token)]);

        $ctx = match ($parsed['prefix']) {
            'pos_at', 'pos_sa' => $this->fromAccessToken($parsed, $token, $mode),
            'pos_ak'           => $this->fromApiKey($parsed, $req, $mode),
            'pos_dv'           => $this->fromDeviceCredential($parsed, $token, $mode),
            default            => throw new UnauthorizedException('This kind of token cannot be used here.', 'WRONG_TOKEN_TYPE'),
        };
        $ctx->accessToken = $token;
        $req->auth = $ctx;
        Logger::setContext(['shop_id' => $ctx->shopId, 'user_id' => $ctx->userId, 'admin_id' => $ctx->adminId, 'grant_id' => $ctx->grantId]);

        // Per-user / per-shop abuse limits on mutations (reads are cheap and already scoped).
        if ($req->isMutation() && $ctx->type === 'user') {
            RateLimiter::hit('api_default_user', 'u:' . $ctx->userId);
            RateLimiter::hit('api_default_shop', 's:' . $ctx->shopId);
        }
        return $next($req);
    }

    private function fromAccessToken(array $p, string $token, string $mode): AuthContext
    {
        $row = $this->cachedRow($p['selector']);
        if ($row === null) {
            $row = DB::one(
                "SELECT t.id AS token_id, t.prefix, t.verifier_hash, t.expires_at, t.revoked_at AS token_revoked_at,
                        g.id AS grant_id, g.shop_id, g.user_id, g.platform_admin_id, g.device_id, g.device_key_id, g.client_type,
                        g.scopes, g.auth_level, g.location_id AS grant_location_id, g.elevated_until, g.impersonated_by,
                        g.last_used_at, g.absolute_expires_at, g.revoked_at AS grant_revoked_at,
                        u.status AS user_status, u.deleted_at AS user_deleted_at, u.role_id, u.name AS user_name, u.staff_no,
                        r.is_owner, r.location_scope,
                        s.status AS shop_status, s.slug AS shop_slug, s.name AS shop_name, s.sku_prefix, s.catalog_version,
                        s.brand_color, s.logo_path, s.owner_user_id,
                        sub.id AS sub_id, sub.plan_id, sub.status AS sub_status, sub.trial_ends_at, sub.current_period_end,
                        sub.grace_ends_at, sub.billing_cycle,
                        d.status AS device_status, d.type AS device_type, d.location_id AS device_location_id,
                        dk.public_key_spki, dk.revoked_at AS key_revoked_at,
                        pa.status AS admin_status, pa.name AS admin_name
                   FROM auth_tokens t
                   JOIN auth_grants g ON g.id = t.grant_id
              LEFT JOIN users u ON u.id = g.user_id AND u.shop_id = g.shop_id
              LEFT JOIN roles r ON r.id = u.role_id
              LEFT JOIN shops s ON s.id = g.shop_id
              LEFT JOIN subscriptions sub ON sub.shop_id = g.shop_id
              LEFT JOIN devices d ON d.id = g.device_id
              LEFT JOIN device_keys dk ON dk.id = g.device_key_id
              LEFT JOIN platform_admins pa ON pa.id = g.platform_admin_id
                  WHERE t.selector = :sel AND t.type = 'access'",
                ['sel' => $p['selector']]
            );
            if ($row !== null) {
                $this->cacheRow($p['selector'], $row);
            }
        }
        if ($row === null || $row['prefix'] !== $p['prefix'] || !TokenService::verifierMatches($p, $row['verifier_hash'])) {
            throw new UnauthorizedException('Invalid or expired sign-in. Please sign in again.', 'INVALID_TOKEN');
        }
        if ($row['token_revoked_at'] !== null || $row['grant_revoked_at'] !== null) {
            throw new UnauthorizedException('You were signed out. Please sign in again.', 'SESSION_REVOKED');
        }
        if (Clock::isPast($row['expires_at'])) {
            throw new UnauthorizedException('Access token expired.', 'TOKEN_EXPIRED');
        }
        if (Clock::isPast($row['absolute_expires_at'])) {
            throw new UnauthorizedException('Your sign-in has expired. Please sign in again.', 'SESSION_EXPIRED');
        }
        if ($row['device_id'] !== null && $row['device_status'] === 'revoked') {
            throw new UnauthorizedException('This device was revoked.', 'DEVICE_REVOKED');
        }
        if ($row['device_key_id'] !== null && $row['key_revoked_at'] !== null) {
            throw new UnauthorizedException('This device key was revoked.', 'DEVICE_KEY_REVOKED');
        }

        $ctx = new AuthContext();
        $ctx->grantId = (int) $row['grant_id'];
        $ctx->tokenId = (int) $row['token_id'];
        $ctx->deviceId = $row['device_id'] !== null ? (int) $row['device_id'] : null;
        $ctx->deviceKeyId = $row['device_key_id'] !== null ? (int) $row['device_key_id'] : null;
        $ctx->publicKeySpki = $row['public_key_spki'];
        $ctx->deviceType = $row['device_type'];
        $ctx->deviceLocationId = $row['device_location_id'] !== null ? (int) $row['device_location_id'] : null;
        $ctx->clientType = $row['client_type'];
        $ctx->scopes = array_filter(explode(',', (string) $row['scopes']));
        $ctx->authLevel = $row['auth_level'];
        $ctx->elevatedUntil = $row['elevated_until'];
        $ctx->impersonatedBy = $row['impersonated_by'] !== null ? (int) $row['impersonated_by'] : null;
        $ctx->lastUsedAt = $row['last_used_at'];

        if ($row['client_type'] === 'superadmin') {
            if ($mode !== 'admin') {
                throw new UnauthorizedException('Super-admin tokens cannot call shop endpoints.', 'WRONG_TOKEN_TYPE');
            }
            if ($row['admin_status'] !== 'active') {
                throw new UnauthorizedException('This account is disabled.', 'ACCOUNT_DISABLED');
            }
            $ctx->type = 'admin';
            $ctx->adminId = (int) $row['platform_admin_id'];
            $ctx->userName = (string) $row['admin_name'];
            $this->touch($ctx);
            return $ctx;
        }

        if ($mode === 'admin') {
            throw new UnauthorizedException('Super-admin sign-in required.', 'WRONG_TOKEN_TYPE');
        }
        if ($mode === 'device') {
            throw new UnauthorizedException('A till credential is required.', 'WRONG_TOKEN_TYPE');
        }
        if ($row['user_id'] === null || $row['user_status'] === null) {
            throw new UnauthorizedException('Invalid sign-in.', 'INVALID_TOKEN');
        }
        if ($row['user_status'] !== 'active' || $row['user_deleted_at'] !== null) {
            throw new UnauthorizedException('This account is not active.', 'ACCOUNT_DISABLED');
        }
        if ($row['shop_status'] === 'suspended' || $row['shop_status'] === 'closed') {
            throw new ForbiddenException('This shop account is suspended. Contact support.', 'SHOP_SUSPENDED');
        }
        if ($row['client_type'] === 'pos' && ($row['device_type'] !== 'pos_till' || $row['device_status'] !== 'active')) {
            throw new UnauthorizedException('POS sign-in is only valid on an active registered till.', 'DEVICE_NOT_TILL');
        }

        $ctx->type = 'user';
        $ctx->shopId = (int) $row['shop_id'];
        $ctx->userId = (int) $row['user_id'];
        $ctx->roleId = (int) $row['role_id'];
        $ctx->isOwner = (int) $row['is_owner'] === 1;
        $ctx->locationScope = (string) $row['location_scope'];
        $ctx->userName = (string) $row['user_name'];
        $ctx->staffNo = $row['staff_no'];
        $ctx->pinnedLocationId = $row['grant_location_id'] !== null ? (int) $row['grant_location_id'] : null;
        $ctx->shop = [
            'id' => (int) $row['shop_id'], 'slug' => $row['shop_slug'], 'name' => $row['shop_name'], 'status' => $row['shop_status'],
            'sku_prefix' => $row['sku_prefix'], 'catalog_version' => (int) $row['catalog_version'], 'brand_color' => $row['brand_color'],
            'logo_path' => $row['logo_path'], 'owner_user_id' => $row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : null,
        ];
        $ctx->subscription = $row['sub_id'] === null ? [] : [
            'id' => (int) $row['sub_id'], 'plan_id' => (int) $row['plan_id'], 'status' => $row['sub_status'],
            'trial_ends_at' => $row['trial_ends_at'], 'current_period_end' => $row['current_period_end'],
            'grace_ends_at' => $row['grace_ends_at'], 'billing_cycle' => $row['billing_cycle'],
        ];

        // LIVE permissions + location scope.
        $ctx->setPermissions(AuthService::loadPermissions($ctx->roleId, $ctx->isOwner));
        if ($ctx->locationScope === 'all') {
            $locs = null;
        } else {
            $locs = array_map('intval', DB::column('SELECT location_id FROM user_locations WHERE shop_id = :s AND user_id = :u',
                ['s' => $ctx->shopId, 'u' => $ctx->userId]));
        }
        if ($ctx->pinnedLocationId !== null) {
            // POS grants act only for the till's branch.
            if ($locs !== null && !in_array($ctx->pinnedLocationId, $locs, true)) {
                TokenService::revokeGrant($ctx->grantId, 'location_changed');
                throw new UnauthorizedException('You are no longer assigned to this branch.', 'WRONG_BRANCH');
            }
            $locs = [$ctx->pinnedLocationId];
        }
        $ctx->setLocationIds($locs);
        $this->touch($ctx);
        return $ctx;
    }

    private function fromApiKey(array $p, Request $req, string $mode): AuthContext
    {
        if ($mode !== 'tenant' && $mode !== 'optional') {
            throw new UnauthorizedException('API keys cannot call this endpoint.', 'WRONG_TOKEN_TYPE');
        }
        $k = DB::one('SELECT k.*, s.status AS shop_status, s.slug AS shop_slug, s.name AS shop_name, s.catalog_version,
                             sub.id AS sub_id, sub.plan_id, sub.status AS sub_status, sub.trial_ends_at, sub.current_period_end, sub.grace_ends_at
                        FROM api_keys k JOIN shops s ON s.id = k.shop_id LEFT JOIN subscriptions sub ON sub.shop_id = k.shop_id
                       WHERE k.selector = :s', ['s' => $p['selector']]);
        if ($k === null || !TokenService::verifierMatches($p, $k['verifier_hash'])) {
            throw new UnauthorizedException('Invalid API key.', 'INVALID_TOKEN');
        }
        if ($k['revoked_at'] !== null || ($k['expires_at'] !== null && Clock::isPast($k['expires_at']))) {
            throw new UnauthorizedException('This API key was revoked or has expired.', 'API_KEY_REVOKED');
        }
        if (in_array($k['shop_status'], ['suspended', 'closed'], true)) {
            throw new ForbiddenException('This shop account is suspended.', 'SHOP_SUSPENDED');
        }
        $allow = Json::tryDecode($k['ip_allowlist'], []);
        if (is_array($allow) && $allow !== [] && !self::ipAllowed($req->ip, $allow)) {
            throw new ForbiddenException('This API key cannot be used from your IP address.', 'IP_NOT_ALLOWED');
        }
        RateLimiter::hitCustom('api_key', (string) $k['id'], (int) $k['rate_limit_per_min'], 60);

        $ctx = new AuthContext();
        $ctx->type = 'api_key';
        $ctx->apiKeyId = (int) $k['id'];
        $ctx->shopId = (int) $k['shop_id'];
        $ctx->clientType = 'api';
        $ctx->scopes = array_filter(explode(',', (string) $k['scopes']));
        $ctx->shop = ['id' => (int) $k['shop_id'], 'slug' => $k['shop_slug'], 'name' => $k['shop_name'], 'status' => $k['shop_status'], 'catalog_version' => (int) $k['catalog_version']];
        $ctx->subscription = $k['sub_id'] === null ? [] : ['id' => (int) $k['sub_id'], 'plan_id' => (int) $k['plan_id'], 'status' => $k['sub_status'],
            'trial_ends_at' => $k['trial_ends_at'], 'current_period_end' => $k['current_period_end'], 'grace_ends_at' => $k['grace_ends_at']];
        $ctx->setPermissions(ApiKeyService::permissionsForScopes($ctx->scopes));
        $ctx->setLocationIds(null);
        if ($k['last_used_at'] === null || Clock::toTs($k['last_used_at']) < Clock::ts() - 60) {
            DB::exec('UPDATE api_keys SET last_used_at = :n, last_used_ip = :ip WHERE id = :id', ['n' => Clock::now(), 'ip' => $req->ip, 'id' => (int) $k['id']]);
        }
        return $ctx;
    }

    private function fromDeviceCredential(array $p, string $token, string $mode): AuthContext
    {
        if ($mode !== 'device') {
            throw new UnauthorizedException('A till credential cannot call business endpoints.', 'WRONG_TOKEN_TYPE');
        }
        $row = DB::one("SELECT t.id AS token_id, t.verifier_hash, t.revoked_at, t.device_key_id, t.shop_id,
                               d.id AS device_id, d.status AS device_status, d.type AS device_type, d.location_id, d.shop_id AS device_shop_id,
                               dk.public_key_spki, dk.revoked_at AS key_revoked_at,
                               s.status AS shop_status, s.slug, s.name AS shop_name,
                               sub.id AS sub_id, sub.plan_id, sub.status AS sub_status, sub.trial_ends_at, sub.current_period_end, sub.grace_ends_at
                          FROM auth_tokens t
                          JOIN devices d ON d.id = t.device_id
                          JOIN device_keys dk ON dk.id = t.device_key_id
                          JOIN shops s ON s.id = d.shop_id
                     LEFT JOIN subscriptions sub ON sub.shop_id = d.shop_id
                         WHERE t.selector = :sel AND t.type = 'device'", ['sel' => $p['selector']]);
        if ($row === null || !TokenService::verifierMatches($p, $row['verifier_hash'])) {
            throw new UnauthorizedException('Invalid till credential.', 'INVALID_TOKEN');
        }
        if ($row['revoked_at'] !== null || $row['device_status'] !== 'active' || $row['key_revoked_at'] !== null) {
            throw new UnauthorizedException('This till has been revoked. Register it again.', 'DEVICE_REVOKED');
        }
        if (in_array($row['shop_status'], ['suspended', 'closed'], true)) {
            throw new ForbiddenException('This shop account is suspended.', 'SHOP_SUSPENDED');
        }
        $ctx = new AuthContext();
        $ctx->type = 'device';
        $ctx->shopId = (int) $row['device_shop_id'];
        $ctx->deviceId = (int) $row['device_id'];
        $ctx->deviceKeyId = (int) $row['device_key_id'];
        $ctx->publicKeySpki = $row['public_key_spki'];
        $ctx->deviceType = $row['device_type'];
        $ctx->deviceLocationId = $row['location_id'] !== null ? (int) $row['location_id'] : null;
        $ctx->clientType = 'pos';
        $ctx->scopes = ['device'];
        $ctx->tokenId = (int) $row['token_id'];
        $ctx->shop = ['id' => (int) $row['device_shop_id'], 'slug' => $row['slug'], 'name' => $row['shop_name'], 'status' => $row['shop_status']];
        $ctx->subscription = $row['sub_id'] === null ? [] : ['id' => (int) $row['sub_id'], 'plan_id' => (int) $row['plan_id'], 'status' => $row['sub_status'],
            'trial_ends_at' => $row['trial_ends_at'], 'current_period_end' => $row['current_period_end'], 'grace_ends_at' => $row['grace_ends_at']];
        $ctx->setLocationIds($ctx->deviceLocationId !== null ? [$ctx->deviceLocationId] : []);
        return $ctx;
    }

    /** last_used_at at most once per minute per grant (no write on every request). */
    private function touch(AuthContext $ctx): void
    {
        $interval = (int) Config::get('auth.last_used_write_interval', 60);
        if ($ctx->lastUsedAt === null || (int) Clock::toTs($ctx->lastUsedAt) < Clock::ts() - $interval) {
            DB::exec('UPDATE auth_grants SET last_used_at = :n WHERE id = :g', ['n' => Clock::now(), 'g' => $ctx->grantId]);
        }
    }

    private function cachedRow(string $selector): ?array
    {
        if (!TokenService::cacheEnabled()) {
            return null;
        }
        $v = apcu_fetch('pos_tok_' . $selector, $ok);
        return $ok && is_array($v) ? $v : null;
    }

    private function cacheRow(string $selector, array $row): void
    {
        if (TokenService::cacheEnabled()) {
            apcu_store('pos_tok_' . $selector, $row, min(30, (int) Config::get('auth.apcu_ttl_seconds', 30)));
        }
    }

    public static function ipAllowed(string $ip, array $list): bool
    {
        foreach ($list as $entry) {
            $entry = trim((string) $entry);
            if ($entry === $ip) {
                return true;
            }
            if (str_contains($entry, '/') && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                [$net, $bits] = explode('/', $entry, 2);
                $bits = (int) $bits;
                if (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $bits >= 0 && $bits <= 32) {
                    $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
                    if ((ip2long($ip) & $mask) === (ip2long($net) & $mask)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}
