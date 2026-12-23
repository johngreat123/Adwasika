<?php
/**
 * Layer-1 idempotency (Section 11D) for POST/PUT/PATCH/DELETE.
 *
 *  Idempotency-Key: <uuid>   required on money/stock routes (opts.idem = 'required' → 400 if missing)
 *  request_hash = sha256(method | route | canonical JSON body | user)
 *
 *  1. INSERT processing row (autocommit) with locked_until = now + 30 s. On duplicate:
 *       different hash                 → 422 IDEMPOTENCY_KEY_REUSED
 *       completed                      → replay stored response (+ Idempotent-Replayed: true)
 *       failed with 4xx                → replay the error
 *       processing, lock in the future → 409 REQUEST_IN_PROGRESS, Retry-After: 2
 *       processing with expired lock,
 *       or failed with 5xx             → atomic takeover (UPDATE … WHERE locked_until < NOW()), run again
 *  2. Business logic and the final "completed" UPDATE run in ONE DB transaction, so they
 *     commit or roll back together. A crash before COMMIT leaves "processing" with an
 *     expired lock; the retry takes over and Layer-2 natural keys stop any double write.
 *  Routes with opts.tx = false (external HTTP calls) store the result after the handler.
 */

declare(strict_types=1);

final class IdempotencyMiddleware implements Middleware
{
    private const LOCK_SECONDS = 30;

    public function handle(Request $req, callable $next): Response
    {
        $mode = $req->route->idempotency();
        if ($mode === 'none' || !$req->isMutation()) {
            return $next($req);
        }
        $key = $req->header('idempotency-key');
        if ($key === null || $key === '') {
            if ($mode === 'required') {
                throw new BadRequestException('An Idempotency-Key header is required for this action.', 'IDEMPOTENCY_KEY_REQUIRED');
            }
            return $next($req);
        }
        $key = strtolower(trim($key));
        if (!Uuid::isValid($key)) {
            throw new BadRequestException('Idempotency-Key must be a UUID.', 'IDEMPOTENCY_KEY_INVALID');
        }

        $ctx = $req->auth;
        $scope = match (true) {
            $ctx !== null && $ctx->shopId !== null => 'shop:' . $ctx->shopId,
            $ctx !== null && $ctx->adminId !== null => 'admin:' . $ctx->adminId,
            default => 'public',
        };
        $userId = $ctx?->userId ?? $ctx?->adminId;
        $hash = $this->requestHash($req, $userId);
        $now = Clock::now();
        $ttlHours = (int) Config::get('jobs.idempotency_ttl_hours', 72);

        $inserted = DB::insert('idempotency_keys', [
            'scope_key'    => $scope,
            'shop_id'      => $ctx?->shopId,
            'user_id'      => $userId,
            'idem_key'     => $key,
            'method'       => $req->method,
            'route'        => mb_substr($req->route->key(), 0, 191),
            'request_hash' => $hash,
            'status'       => 'processing',
            'locked_until' => Clock::plus(self::LOCK_SECONDS),
            'created_at'   => $now,
            'expires_at'   => Clock::plus($ttlHours * 3600),
        ], true);

        if ($inserted === 0) {
            $row = DB::one('SELECT * FROM idempotency_keys WHERE scope_key = :s AND idem_key = :k', ['s' => $scope, 'k' => $key]);
            if ($row === null) {
                throw new ConflictException('Please retry.', 'REQUEST_IN_PROGRESS', null, ['Retry-After' => '2']);
            }
            if (!hash_equals((string) $row['request_hash'], $hash)) {
                throw new UnprocessableException('This Idempotency-Key was already used for a different request.', 'IDEMPOTENCY_KEY_REUSED');
            }
            if ($row['status'] === 'completed' || ($row['status'] === 'failed' && (int) $row['response_code'] < 500)) {
                return $this->replay($row);
            }
            if ($row['status'] === 'processing' && Clock::isFuture($row['locked_until'])) {
                throw new ConflictException('This request is still being processed. Please wait.', 'REQUEST_IN_PROGRESS', null, ['Retry-After' => '2']);
            }
            // Crashed worker (expired lock) or a 5xx failure: take over atomically.
            $taken = DB::exec("UPDATE idempotency_keys SET status = 'processing', locked_until = :lu, response_code = NULL, response_body = NULL
                                WHERE id = :id AND request_hash = :h
                                  AND ((status = 'processing' AND locked_until < :now) OR (status = 'failed' AND response_code >= 500))",
                ['lu' => Clock::plus(self::LOCK_SECONDS), 'id' => (int) $row['id'], 'h' => $hash, 'now' => Clock::now()]);
            if ($taken !== 1) {
                throw new ConflictException('This request is still being processed. Please wait.', 'REQUEST_IN_PROGRESS', null, ['Retry-After' => '2']);
            }
            $idemId = (int) $row['id'];
            Logger::info('idempotency_takeover', ['idem_id' => $idemId]);
        } else {
            $idemId = $inserted;
        }

        $useTx = $req->route->opt('tx', true) !== false;
        try {
            if ($useTx) {
                return DB::transaction(function () use ($req, $next, $idemId): Response {
                    $resp = $next($req);
                    $this->complete($idemId, $resp, $req);
                    return $resp;
                });
            }
            $resp = $next($req);
            $this->complete($idemId, $resp, $req);
            return $resp;
        } catch (Throwable $e) {
            // Business writes were rolled back. Record the outcome so retries behave correctly.
            $err = ErrorRenderer::render($e, $req->requestId);
            DB::exec("UPDATE idempotency_keys SET status = 'failed', response_code = :c, response_body = :b, locked_until = :now WHERE id = :id",
                ['c' => $err->status, 'b' => $err->status < 500 ? $err->body : null, 'now' => Clock::now(), 'id' => $idemId]);
            throw $e;
        }
    }

    private function complete(int $id, Response $resp, Request $req): void
    {
        $resource = $req->attributes['resource'] ?? [null, null];
        $status = $resp->status >= 400 ? 'failed' : 'completed';
        DB::exec('UPDATE idempotency_keys SET status = :st, response_code = :c, response_body = :b, resource_type = :rt, resource_id = :ri, locked_until = :now
                   WHERE id = :id', [
            'st' => $status, 'c' => $resp->status, 'b' => $resp->body, 'rt' => $resource[0], 'ri' => $resource[1],
            'now' => Clock::now(), 'id' => $id,
        ]);
    }

    private function replay(array $row): Response
    {
        $r = new Response((int) $row['response_code'], $row['response_body'], [
            'Content-Type'        => 'application/json; charset=utf-8',
            'Idempotent-Replayed' => 'true',
        ]);
        return $r;
    }

    private function requestHash(Request $req, ?int $userId): string
    {
        if ($req->files) {
            $parts = [];
            foreach ($req->files as $name => $f) {
                $parts[$name] = is_array($f) && isset($f['tmp_name']) && is_string($f['tmp_name']) && is_file($f['tmp_name']) ? hash_file('sha256', $f['tmp_name']) : null;
            }
            $body = Json::canonical(['post' => $req->post, 'files' => $parts]);
        } else {
            $data = trim($req->rawBody) === '' ? [] : json_decode($req->rawBody, true);
            $body = is_array($data) ? Json::canonical($data) : $req->rawBody;
        }
        return hash('sha256', $req->method . '|' . $req->route->key() . '|' . json_encode($req->params) . '|' . $body . '|' . ($userId ?? 0));
    }
}
