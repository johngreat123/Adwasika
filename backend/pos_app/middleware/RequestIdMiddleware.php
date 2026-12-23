<?php
/**
 * X-Request-Id (Section 11C-2): taken from the client when it is a safe short token,
 * otherwise generated. Appears in every log line, error response and audit row.
 */

declare(strict_types=1);

final class RequestIdMiddleware
{
    public static function assign(Request $req): void
    {
        $id = $req->header('x-request-id');
        if ($id === null || !preg_match('/^[A-Za-z0-9._-]{8,64}$/', $id)) {
            $id = Uuid::v7();
        }
        $req->requestId = $id;
        Logger::resetContext();
        Logger::setContext(['request_id' => $id, 'method' => $req->method, 'path' => $req->path]);
    }
}
