<?php
/**
 * /v1/auth/* (Section 3A.9). Thin wrapper around AuthService.
 */

declare(strict_types=1);

final class AuthController extends Controller
{
    public function login(Request $req): Response
    {
        $r = AuthService::login($req);
        return $this->ok($r, $r['status'] === 'ok' ? 'Signed in' : 'Two-step verification needed');
    }

    public function mfa(Request $req): Response
    {
        return $this->ok(AuthService::mfa($req, 'user'), 'Signed in');
    }

    public function pin(Request $req): Response
    {
        return $this->ok(AuthService::pin($req, $this->ctx($req)), 'Signed in');
    }

    public function refresh(Request $req): Response
    {
        return $this->ok(AuthService::refresh($req), 'Token refreshed');
    }

    public function signout(Request $req): Response
    {
        AuthService::signout($this->ctx($req));
        return $this->ok(null, 'Signed out');
    }

    public function signoutAll(Request $req): Response
    {
        $n = AuthService::signoutAll($this->ctx($req));
        return $this->ok(['grants_revoked' => $n], 'Signed out on all devices');
    }

    public function stepUp(Request $req): Response
    {
        return $this->ok(AuthService::stepUp($req, $this->ctx($req)), 'Confirmed');
    }

    public function override(Request $req): Response
    {
        return $this->ok(AuthService::override($req, $this->ctx($req)), 'Approved');
    }

    /** GET /auth/grants — the caller's own active sign-ins. */
    public function grants(Request $req): Response
    {
        $ctx = $this->ctx($req);
        if ($ctx->type === 'admin') {
            $rows = DB::all('SELECT g.*, d.name AS device_name, d.type AS device_type, d.platform, d.user_agent AS device_user_agent
                               FROM auth_grants g LEFT JOIN devices d ON d.id = g.device_id
                              WHERE g.platform_admin_id = :a AND g.revoked_at IS NULL AND g.absolute_expires_at > :now
                              ORDER BY g.last_used_at DESC', ['a' => $ctx->adminId, 'now' => Clock::now()]);
        } else {
            $rows = GrantController::activeGrantsFor($ctx->shopId(), $ctx->userIdOrFail());
        }
        return $this->ok(array_map(static fn (array $g): array => GrantController::present($g, $ctx->grantId), $rows));
    }

    /** DELETE /auth/grants/{id} — end one of my own sign-ins. */
    public function revokeGrant(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $id = $req->paramInt('id');
        $col = $ctx->type === 'admin' ? 'platform_admin_id' : 'user_id';
        $sid = $ctx->type === 'admin' ? $ctx->adminId : $ctx->userIdOrFail();
        $g = DB::one("SELECT * FROM auth_grants WHERE id = :id AND $col = :s", ['id' => $id, 's' => $sid]);
        if ($g === null) {
            throw new NotFoundException('Sign-in not found.');
        }
        TokenService::revokeGrant($id, 'user_revoked');
        if ($ctx->type !== 'admin') {
            AuditService::log($ctx, 'auth.grant_revoke', 'auth_grant', $id, null, ['device_id' => $g['device_id']]);
        }
        return $this->ok(['id' => $id, 'revoked' => true], 'Signed out that device');
    }

    public function forgot(Request $req): Response
    {
        AuthService::forgot($req);
        // Same answer whether or not the account exists (no enumeration).
        return $this->ok(null, 'If an account matches, we have sent a reset link.');
    }

    public function reset(Request $req): Response
    {
        AuthService::reset($req);
        return $this->ok(null, 'Password changed. Please sign in.');
    }

    public function changePassword(Request $req): Response
    {
        return $this->ok(AuthService::changePassword($req, $this->ctx($req)), 'Password changed');
    }

    public function acceptInvite(Request $req): Response
    {
        $r = AuthService::acceptInvite($req);
        return $this->created($req, $r, 'user', (int) $r['user_id'], 'Welcome! Your account is ready.');
    }

    /** GET /public/invitations/{token} — show shop name, role and branches before accepting. */
    public function invitePreview(Request $req): Response
    {
        $ott = TokenService::findOneTime($req->param('token'), 'invite');
        $inv = $ott === null ? null : DB::one('SELECT i.*, r.name AS role_name, s.name AS shop_name, s.slug, s.logo_path, s.brand_color
                                                FROM invitations i JOIN roles r ON r.id = i.role_id JOIN shops s ON s.id = i.shop_id
                                               WHERE i.one_time_token_id = :t', ['t' => (int) $ott['id']]);
        if ($inv === null || $inv['active_marker'] === null || $inv['accepted_at'] !== null || $inv['revoked_at'] !== null || Clock::isPast($inv['expires_at'])) {
            throw new NotFoundException('This invitation is invalid or has expired.', 'INVITE_INVALID');
        }
        $locIds = array_map('intval', Json::tryDecode($inv['location_ids'], []) ?: []);
        $locs = $locIds === [] ? [] : DB::all('SELECT id, name, type FROM locations WHERE shop_id = :s AND id IN (' . implode(',', $locIds) . ')', ['s' => (int) $inv['shop_id']]);
        return $this->ok([
            'shop'       => ['name' => $inv['shop_name'], 'slug' => $inv['slug'], 'logo_url' => $inv['logo_path'], 'brand_color' => $inv['brand_color']],
            'name'       => $inv['name'],
            'email'      => $inv['email'] !== null ? Crypto::mask((string) $inv['email']) : null,
            'phone'      => $inv['phone'] !== null ? Phone::mask((string) $inv['phone']) : null,
            'role'       => $inv['role_name'],
            'locations'  => $locs,
            'expires_at' => Clock::iso($inv['expires_at']),
        ]);
    }

    public function me(Request $req): Response
    {
        return $this->ok(MeController::payload($this->ctx($req)));
    }

    public function setPin(Request $req): Response
    {
        return $this->ok(AuthService::setPin($req, $this->ctx($req)), 'PIN saved');
    }

    public function mfaSetup(Request $req): Response
    {
        return $this->ok(AuthService::mfaSetup($this->ctx($req)), 'Scan the code with your authenticator app');
    }

    public function mfaConfirm(Request $req): Response
    {
        return $this->ok(AuthService::mfaConfirm($req, $this->ctx($req)), 'Two-step verification is on');
    }

    public function mfaDisable(Request $req): Response
    {
        return $this->ok(AuthService::mfaDisable($this->ctx($req)), 'Two-step verification is off');
    }

    public function mfaBackupCodes(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $uid = $ctx->userIdOrFail();
        $confirmed = DB::value('SELECT confirmed_at FROM mfa_secrets WHERE user_id = :u', ['u' => $uid]);
        if ($confirmed === null || $confirmed === false) {
            throw new UnprocessableException('Turn on two-step verification first.', 'MFA_NOT_ENABLED');
        }
        $codes = AuthService::regenerateBackupCodes('user', $uid, $ctx->shopId);
        AuditService::log($ctx, 'user.mfa_backup_codes', 'user', $uid, null, ['regenerated' => true]);
        return $this->ok(['backup_codes' => $codes], 'New backup codes. Old codes no longer work.');
    }
}
