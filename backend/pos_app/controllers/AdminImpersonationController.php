<?php
/**
 * Impersonate a shop owner (spec 4.6): a separate short grant (30 min) flagged impersonated_by,
 * bound to the admin's own device key, shown as a banner in the UI and fully audited.
 */

declare(strict_types=1);

final class AdminImpersonationController extends Controller
{
    public function start(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $id = $req->paramInt('id');
        $in = $this->validate($req, ['reason' => 'required|string|min:5|max:255']);
        $shop = DB::one('SELECT * FROM shops WHERE id = :id', ['id' => $id]);
        if ($shop === null) {
            throw new NotFoundException('Shop not found');
        }
        $owner = $shop['owner_user_id'] !== null
            ? DB::one('SELECT * FROM users WHERE id = :u AND shop_id = :s AND deleted_at IS NULL', ['u' => (int) $shop['owner_user_id'], 's' => $id])
            : null;
        if ($owner === null) {
            throw new ConflictException('This shop has no owner account to impersonate.', 'NO_OWNER');
        }
        if ($ctx->deviceId === null || $ctx->deviceKeyId === null) {
            throw new ForbiddenException('Impersonation needs a device-bound admin sign-in.', 'DEVICE_REQUIRED');
        }
        $pair = DB::transaction(static function () use ($ctx, $req, $shop, $owner, $in): array {
            $grant = TokenService::createGrant([
                'shop_id' => (int) $shop['id'], 'user_id' => (int) $owner['id'], 'device_id' => $ctx->deviceId, 'device_key_id' => $ctx->deviceKeyId,
                'client_type' => 'backoffice', 'scopes' => ['backoffice', 'reports', 'admin'], 'auth_level' => 'mfa',
                'impersonated_by' => $ctx->adminId, 'ip' => $req->ip, 'user_agent' => $req->userAgent(),
                'absolute_seconds' => TokenService::absoluteSecondsFor('backoffice', true),
            ]);
            AuditService::logAs('platform_admin', $ctx->adminId, (int) $shop['id'], 'admin.impersonation_started', 'user', (int) $owner['id'], null,
                ['grant_id' => (int) $grant['id']], $in['reason'], $ctx->adminId);
            AuditService::logAs('platform_admin', $ctx->adminId, null, 'admin.impersonation_started', 'shop', (int) $shop['id'], null,
                ['grant_id' => (int) $grant['id'], 'owner_user_id' => (int) $owner['id']], $in['reason']);
            SecurityEventService::record('impersonation_started', 'warning',
                ['shop_id' => (int) $shop['id'], 'user_id' => (int) $owner['id'], 'platform_admin_id' => $ctx->adminId, 'grant_id' => (int) $grant['id']],
                ['reason' => $in['reason']]);
            return TokenService::issuePair($grant);
        });
        unset($pair['_refresh_id']);
        return $this->ok($pair + [
            'shop' => ['id' => (int) $shop['id'], 'slug' => $shop['slug'], 'name' => $shop['name']],
            'user' => ['id' => (int) $owner['id'], 'name' => $owner['name']],
        ], 'Impersonation started (30 minutes)');
    }
}
