<?php
/**
 * Small router over the routes.php table.
 * Static paths win over parameterised ones ("/v1/products/lookup" before "/v1/products/{id}").
 */

declare(strict_types=1);

final class Router
{
    /** @var Route[] */
    private array $static = [];
    /** @var Route[] */
    private array $dynamic = [];
    /** @var Route[] */
    private array $all = [];

    public function __construct(array $table)
    {
        foreach ($table as $row) {
            [$method, $path, $handler, $perm, $scope] = $row;
            $route = new Route(strtoupper($method), $path, $handler, $perm, $scope, $row[5] ?? []);
            $this->all[] = $route;
            if ($route->hasParams) {
                $this->dynamic[] = $route;
            } else {
                $this->static[$route->method . ' ' . $route->path] = $route;
            }
        }
    }

    /** @return array{0: Route, 1: array<string,string>} */
    public function match(string $method, string $path): array
    {
        $lookup = $method === 'HEAD' ? 'GET' : $method;
        if (isset($this->static[$lookup . ' ' . $path])) {
            return [$this->static[$lookup . ' ' . $path], []];
        }
        $allowed = [];
        foreach ($this->static as $route) {
            if ($route->path === $path) {
                $allowed[] = $route->method;
            }
        }
        foreach ($this->dynamic as $route) {
            if (preg_match($route->regex, $path, $m)) {
                if ($route->method === $lookup) {
                    $params = [];
                    foreach ($route->paramNames as $n) {
                        $params[$n] = $m[$n];
                    }
                    return [$route, $params];
                }
                $allowed[] = $route->method;
            }
        }
        if ($allowed) {
            throw new ApiException(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.', null, null, ['Allow' => implode(', ', array_unique($allowed))]);
        }
        throw new NotFoundException('Endpoint not found.', 'ROUTE_NOT_FOUND');
    }

    /** @return Route[] */
    public function routes(): array
    {
        return $this->all;
    }

    /** Methods registered for a path (CORS preflight). */
    public function methodsFor(string $path): array
    {
        $methods = [];
        foreach ($this->all as $r) {
            if ($r->path === $path || ($r->hasParams && preg_match($r->regex, $path))) {
                $methods[] = $r->method;
            }
        }
        return array_values(array_unique($methods));
    }
}
