<?php
/**
 * HTTP kernel: request id → CORS/preflight → route match → middleware chain → controller.
 *
 * Chain for authenticated routes (Section 3, in this order):
 *   RateLimit → Maintenance → Auth (token + user/shop) → DeviceProof → Subscription → Scope
 *   → Permission → LocationScope → PlanLimit/Feature → StepUp → OverrideToken → PeriodLock
 *   → Idempotency (business transaction) → Controller
 */

declare(strict_types=1);

final class Kernel
{
    private static ?Router $router = null;

    public static function router(): Router
    {
        return self::$router ??= new Router(require POS_APP_ROOT . '/routes.php');
    }

    public static function handleGlobals(): void
    {
        try {
            $req = Request::fromGlobals();
        } catch (ApiException $e) {
            Response::error($e->errorCode, $e->getMessage(), $e->status, null, null, '')->send();
            return;
        }
        $resp = self::handle($req);
        $resp->send();
        Logger::access([
            'status' => $resp->status,
            'ms'     => (int) round((microtime(true) - POS_START) * 1000),
            'route'  => $req->route?->key(),
            'ip'     => Crypto::pseudonym($req->ip),
        ]);
    }

    public static function handle(Request $req): Response
    {
        RequestIdMiddleware::assign($req);
        Current::set($req);
        $cors = CorsMiddleware::headers($req);
        try {
            if ($req->method === 'OPTIONS') {
                $resp = CorsMiddleware::preflight($req, self::router()->methodsFor($req->path));
            } else {
                [$route, $params] = self::router()->match($req->method, $req->path);
                $req->route = $route;
                $req->params = $params;
                Logger::setContext(['route' => $route->key()]);
                $resp = self::pipeline($req);
            }
        } catch (Throwable $e) {
            $resp = ErrorRenderer::render($e, $req->requestId);
        }
        foreach ($cors as $k => $v) {
            $resp->headers[$k] = $v;
        }
        $resp->headers['X-Request-Id'] = $req->requestId;
        $resp->headers['X-Server-Time'] = (string) Clock::ts();
        $resp->headers['X-Content-Type-Options'] = 'nosniff';
        if (!isset($resp->headers['Cache-Control'])) {
            $resp->headers['Cache-Control'] = 'no-store';
        }
        if ($req->method === 'HEAD') {
            $resp->body = null;
        }
        return $resp;
    }

    private static function pipeline(Request $req): Response
    {
        $stack = [
            new RateLimitMiddleware(),
            new MaintenanceMiddleware(),
            new AuthMiddleware(),
            new DeviceProofMiddleware(),
            new SubscriptionMiddleware(),
            new ScopeMiddleware(),
            new PermissionMiddleware(),
            new LocationScopeMiddleware(),
            new PlanLimitMiddleware(),
            new StepUpMiddleware(),
            new OverrideTokenMiddleware(),
            new PeriodLockMiddleware(),
            new IdempotencyMiddleware(),
        ];
        $core = static fn (Request $r): Response => self::dispatch($r);
        $next = array_reduce(array_reverse($stack), static function (callable $next, Middleware $mw): callable {
            return static fn (Request $r): Response => $mw->handle($r, $next);
        }, $core);
        $resp = $next($req);
        if ($req->route->opt('etag', false) && $req->method === 'GET' && $resp->status === 200 && $resp->body !== null) {
            $etag = 'W/"' . substr(hash('sha256', $resp->body), 0, 32) . '"';
            $resp->headers['ETag'] = $etag;
            $resp->headers['Cache-Control'] = 'private, no-cache';
            $inm = $req->header('if-none-match');
            if ($inm !== null && trim($inm) === $etag) {
                return new Response(304, null, ['ETag' => $etag, 'Cache-Control' => 'private, no-cache']);
            }
        }
        return $resp;
    }

    private static function dispatch(Request $req): Response
    {
        [$class, $method] = explode('@', $req->route->handler, 2);
        if (!class_exists($class) || !method_exists($class, $method)) {
            Logger::error('handler_missing', ['handler' => $req->route->handler]);
            throw new ApiException(501, 'NOT_IMPLEMENTED', 'This feature is not available on this server.');
        }
        $resp = (new $class())->$method($req);
        if (!$resp instanceof Response) {
            throw new LogicException($req->route->handler . ' must return a Response');
        }
        return $resp;
    }
}
