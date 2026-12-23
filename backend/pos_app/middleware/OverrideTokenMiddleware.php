<?php
/**
 * Picks up X-Override-Token (manager override, Section 3A.3) and makes it available to the
 * service, which consumes it for ONE exact action inside its transaction
 * (OverrideService::consume). Malformed tokens are rejected here; when a route declares
 * opts.override = 'required' the header must be present.
 */

declare(strict_types=1);

final class OverrideTokenMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $h = $req->header('x-override-token');
        if ($h !== null && $h !== '') {
            $p = TokenService::parse($h);
            if ($p === null || $p['prefix'] !== 'pos_ot') {
                throw new ForbiddenException('The manager override is not valid.', 'OVERRIDE_INVALID');
            }
            $req->attributes['override_token'] = $h;
        } elseif ($req->route->opt('override') === 'required') {
            throw new ForbiddenException('A manager override is required for this action.', 'OVERRIDE_REQUIRED');
        }
        return $next($req);
    }
}
