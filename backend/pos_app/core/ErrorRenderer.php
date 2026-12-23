<?php
/**
 * Turns any Throwable into the standard error envelope.
 * Production never leaks stack traces; APP_DEBUG adds exception details.
 * Common DB constraint errors become meaningful 409/422 codes instead of 500.
 */

declare(strict_types=1);

final class ErrorRenderer
{
    public static function render(Throwable $e, string $requestId): Response
    {
        if ($e instanceof ApiException) {
            return Response::error($e->errorCode, $e->getMessage(), $e->status, $e->errors, $e->data, $requestId, $e->headers);
        }
        if ($e instanceof PDOException) {
            if (DB::isDuplicateKey($e)) {
                return Response::error('DUPLICATE', 'This record already exists (a unique value is already in use).', 409, null, null, $requestId);
            }
            if (DB::isCheckViolation($e)) {
                return Response::error('CONSTRAINT_VIOLATION', 'This change breaks a data rule (e.g. the same person cannot create and approve).', 422, null, null, $requestId);
            }
            if (DB::isForeignKeyViolation($e)) {
                return Response::error('INVALID_REFERENCE', 'A referenced record does not exist in this shop.', 422, null, null, $requestId);
            }
            if (str_contains($e->getMessage(), 'immutable')) {
                return Response::error('IMMUTABLE_RECORD', 'Financial and ledger records cannot be changed. Post a reversal instead.', 409, null, null, $requestId);
            }
        }
        if ($e instanceof JsonException) {
            return Response::error('INVALID_JSON', 'Invalid JSON.', 400, null, null, $requestId);
        }
        Logger::exception($e);
        $data = Config::debug() ? ['exception' => get_class($e), 'error' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine(),
            'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 15)] : null;
        return Response::error('INTERNAL_ERROR', 'Something went wrong on our side. Please try again. Reference: ' . $requestId, 500, null, $data, $requestId);
    }
}
