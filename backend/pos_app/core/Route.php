<?php
/**
 * One row of routes.php:  [method, path, 'Controller@action', permission, scope_rule, options]
 *
 * permission : null (any authenticated principal) | 'perm.key' | 'a.b|c.d' (any of)
 * scope_rule : null | 'body:<field>' | 'query:<field>' | 'param:<name>' | 'service' (checked in the service)
 * options    :
 *   auth     'tenant' (default) | 'public' | 'optional' | 'device' (pos_dv credential) | 'admin' (pos_sa) | 'refresh'
 *   pos      true  → callable by POS-scoped (PIN) grants
 *   api      true  → callable by API keys (GET only)
 *   proof    true  → X-Device-Proof required (always required for POS grants)
 *   idem     'required' | 'optional' | 'none'   (default: optional for mutations, none for GET)
 *   tx       false → idempotency record is not wrapped in the business transaction (external HTTP calls)
 *   stepup   true  → grant must be elevated (5-minute window)
 *   sub      'exempt' (billing/renewal) | 'readonly' (exports allowed while expired)
 *   limit    'branches' | 'warehouses' | 'users'  (plan limit on create)
 *   feature  plan feature key that must be enabled (plan_features)
 *   rate     rate_limits config key applied per IP before auth
 *   etag     true → weak ETag / If-None-Match handling
 */

declare(strict_types=1);

final class Route
{
    public readonly string $regex;
    public readonly array $paramNames;
    public readonly bool $hasParams;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $handler,
        public readonly ?string $permission,
        public readonly ?string $scope,
        public readonly array $opts = []
    ) {
        preg_match_all('/\{([a-zA-Z_]+)\}/', $path, $m);
        $this->paramNames = $m[1];
        $this->hasParams = $m[1] !== [];
        $this->regex = '#^' . preg_replace('/\\\\\{([a-zA-Z_]+)\\\\\}/', '(?P<$1>[^/]+)', preg_quote($path, '#')) . '$#';
    }

    public function opt(string $key, mixed $default = null): mixed
    {
        return $this->opts[$key] ?? $default;
    }

    public function authMode(): string
    {
        return (string) ($this->opts['auth'] ?? 'tenant');
    }

    public function idempotency(): string
    {
        if (isset($this->opts['idem'])) {
            return $this->opts['idem'];
        }
        return in_array($this->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? 'optional' : 'none';
    }

    /** Stable key used in idempotency records and logs, e.g. "POST /v1/sales/{id}/void". */
    public function key(): string
    {
        return $this->method . ' ' . $this->path;
    }
}
