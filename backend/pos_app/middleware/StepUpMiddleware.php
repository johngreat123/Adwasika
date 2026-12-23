<?php
/**
 * Sensitive actions (opts.stepup) need a recent re-authentication: the grant's
 * elevated_until must be in the future (5-minute window after POST /auth/step-up).
 */

declare(strict_types=1);

final class StepUpMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $ctx = $req->auth;
        if ($ctx !== null && $req->route->opt('stepup', false) && !$ctx->isElevated()) {
            throw new ForbiddenException('Please confirm your password or authenticator code to continue.', 'STEP_UP_REQUIRED');
        }
        return $next($req);
    }
}
