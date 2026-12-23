<?php
/**
 * CORS: allow-list of the app's own origin(s) only (Section 3). Bearer tokens only, so
 * Access-Control-Allow-Credentials is NEVER sent. Unknown origins get no CORS headers
 * and the browser blocks the response.
 */

declare(strict_types=1);

final class CorsMiddleware
{
    public const ALLOW_HEADERS = 'Authorization, Content-Type, Idempotency-Key, X-Device-Proof, X-Request-Id, X-Override-Token, If-Match, If-None-Match, X-App-Version, X-Device-Id';
    public const EXPOSE_HEADERS = 'X-Request-Id, X-Server-Time, Idempotent-Replayed, Retry-After, ETag, Content-Disposition';

    public static function headers(Request $req): array
    {
        $origin = $req->header('origin');
        if ($origin === null) {
            return [];
        }
        $allowed = (array) Config::get('cors.allowed_origins', []);
        if (!in_array($origin, $allowed, true)) {
            return ['Vary' => 'Origin'];
        }
        return [
            'Access-Control-Allow-Origin'   => $origin,
            'Vary'                          => 'Origin',
            'Access-Control-Expose-Headers' => self::EXPOSE_HEADERS,
        ];
    }

    public static function preflight(Request $req, array $methods): Response
    {
        $r = new Response(204, null, self::headers($req));
        if (isset($r->headers['Access-Control-Allow-Origin'])) {
            $r->headers['Access-Control-Allow-Methods'] = implode(', ', array_unique(array_merge($methods, ['OPTIONS'])));
            $r->headers['Access-Control-Allow-Headers'] = self::ALLOW_HEADERS;
            $r->headers['Access-Control-Max-Age'] = '600';
        }
        return $r;
    }
}
