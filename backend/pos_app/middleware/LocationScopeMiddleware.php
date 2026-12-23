<?php
/**
 * Step 5: the caller may act on this branch / warehouse.
 * scope_rule: 'body:<field>' | 'query:<field>' | 'param:<name>' | 'service' | null
 * The value is checked against the caller's LIVE location list (null list = all locations).
 * Entity-based checks (e.g. "may this user approve transfer #12?") are done in the
 * service with AuthContext::requireLocation() — rule 'service'.
 */

declare(strict_types=1);

final class LocationScopeMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $rule = $req->route->scope;
        $ctx = $req->auth;
        if ($rule === null || $rule === 'service' || $ctx === null || $ctx->type === 'admin') {
            return $next($req);
        }
        [$source, $field] = array_pad(explode(':', $rule, 2), 2, '');
        $value = match ($source) {
            'body'  => $req->json()[$field] ?? null,
            'query' => $req->query[$field] ?? null,
            'param' => $req->params[$field] ?? null,
            default => throw new LogicException('Bad scope rule ' . $rule),
        };
        if ($value === null || $value === '') {
            return $next($req);
        }
        if (!(is_int($value) || (is_string($value) && preg_match('/^[1-9]\d{0,17}$/', $value)))) {
            throw ValidationException::field($field, 'Must be a valid location id.');
        }
        $ctx->requireLocation((int) $value);
        return $next($req);
    }
}
