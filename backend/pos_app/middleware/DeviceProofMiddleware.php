<?php
/**
 * Proof of possession (Section 3A.4). Required when:
 *   - the route says opts.proof (checkout, sync, payments, stock/transfer actions, step-up actions, refresh)
 *   - the grant is POS-scoped (every request) or the caller is a till credential
 *   - shop setting require_device_proof_backoffice_reads is on (back-office reads)
 * When a proof is sent but not required, it is still verified (a bad proof never passes).
 * API keys have no device key and are limited to read-only routes.
 */

declare(strict_types=1);

final class DeviceProofMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $ctx = $req->auth;
        if ($ctx === null || $ctx->type === 'api_key') {
            return $next($req);
        }
        $required = (bool) $req->route->opt('proof', false)
            || $ctx->type === 'device'
            || $ctx->isPosGrant()
            || ($ctx->shopId !== null && $req->method === 'GET' && Settings::bool($ctx->shopId, 'require_device_proof_backoffice_reads'));
        $present = $req->header('x-device-proof') !== null;
        if (!$required && !$present) {
            return $next($req);
        }
        if ($ctx->publicKeySpki === null || $ctx->deviceKeyId === null) {
            throw new UnauthorizedException('This sign-in is not bound to a device. Please sign in again.', 'DEVICE_PROOF_REQUIRED');
        }
        $result = DeviceProof::check($req, $ctx->publicKeySpki, $ctx->deviceKeyId, $ctx->accessToken);
        if ($result !== DeviceProof::OK) {
            if ($result === DeviceProof::BAD_SIGNATURE) {
                SecurityEventService::record('bad_device_proof', 'warning',
                    ['shop_id' => $ctx->shopId, 'user_id' => $ctx->userId, 'platform_admin_id' => $ctx->adminId, 'device_id' => $ctx->deviceId, 'grant_id' => $ctx->grantId],
                    ['route' => $req->route->key()]);
            }
            throw DeviceProof::exception($result);
        }
        $req->attributes['proof_verified'] = true;
        return $next($req);
    }
}
