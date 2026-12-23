<?php
/**
 * Token-scope gate:
 *  - POS (PIN) grants may only call routes marked opts.pos (scope "pos" only, Section 3A.6)
 *  - API keys may only call GET routes marked opts.api (read-mostly, Section 3A.3)
 *  - till credentials may only call opts.auth = 'device' routes (enforced in AuthMiddleware)
 */

declare(strict_types=1);

final class ScopeMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $ctx = $req->auth;
        if ($ctx === null) {
            return $next($req);
        }
        if ($ctx->type === 'user' && $ctx->isPosGrant() && !$req->route->opt('pos', false)) {
            throw new ForbiddenException('This is not available on the till. Use the back office.', 'POS_SCOPE_ONLY');
        }
        if ($ctx->type === 'api_key' && (!$req->route->opt('api', false) || $req->method !== 'GET')) {
            throw new ForbiddenException('API keys cannot call this endpoint.', 'API_SCOPE_DENIED');
        }
        return $next($req);
    }
}
