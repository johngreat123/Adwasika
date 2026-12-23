<?php
/**
 * Base controller: thin helpers only. Business rules live in services; services own
 * transactions (the idempotency middleware may already have opened the outer one).
 */

declare(strict_types=1);

abstract class Controller
{
    protected function ctx(Request $req): AuthContext
    {
        return $req->auth();
    }

    protected function tenant(Request $req): TenantRepository
    {
        return $req->auth()->tenant();
    }

    protected function validate(Request $req, array $rules): array
    {
        return Validator::make($req->json(), $rules);
    }

    protected function ok(mixed $data = null, string $message = 'OK'): Response
    {
        return Response::json($data, 200, $message);
    }

    protected function created(Request $req, mixed $data, string $resourceType, ?int $id, string $message = 'Created'): Response
    {
        $req->attributes['resource'] = [$resourceType, $id];
        return Response::created($data, $message);
    }

    /** Mark the resource touched by a mutation (stored with the idempotency record). */
    protected function resource(Request $req, string $type, ?int $id): void
    {
        $req->attributes['resource'] = [$type, $id];
    }

    /** Remove cost / profit / margin fields unless the caller has cost.view (Section 3). */
    protected function redact(Request $req, array $rows): array
    {
        return Redactor::forContext($req->auth(), $rows);
    }
}
