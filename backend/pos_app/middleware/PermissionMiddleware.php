<?php
/** Step 4: route permission key ("a.b" or any-of "a.b|c.d"), checked against LIVE permissions. */

declare(strict_types=1);

final class PermissionMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $perm = $req->route->permission;
        $ctx = $req->auth;
        if ($perm === null || $ctx === null || $ctx->type === 'admin' || $ctx->type === 'device') {
            return $next($req);
        }
        $ctx->require($perm);
        return $next($req);
    }
}
