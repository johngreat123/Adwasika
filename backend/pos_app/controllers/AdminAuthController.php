<?php
/**
 * Super Admin sign-in (Section 3A.2): password + device proof, then TOTP ALWAYS.
 * Tokens are pos_sa (8 h absolute) and only work on /v1/admin/* routes.
 * Refresh goes through /v1/auth/refresh (the grant decides the token type).
 */

declare(strict_types=1);

final class AdminAuthController extends Controller
{
    public function login(Request $req): Response
    {
        return $this->ok(AuthService::adminLogin($req), 'Enter your authenticator code');
    }

    public function mfa(Request $req): Response
    {
        return $this->ok(AuthService::mfa($req, 'admin'), 'Signed in');
    }

    public function signout(Request $req): Response
    {
        AuthService::signout($this->ctx($req));
        return $this->ok(null, 'Signed out');
    }

    public function stepUp(Request $req): Response
    {
        return $this->ok(AuthService::stepUp($req, $this->ctx($req)), 'Confirmed');
    }

    public function me(Request $req): Response
    {
        return $this->ok(MeController::payload($this->ctx($req)));
    }
}
