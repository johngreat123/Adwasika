<?php
declare(strict_types=1);

/** HTTP 409 — Conflict */
class ConflictException extends ApiException
{
    public function __construct(string $message = 'Conflict', string $code = 'CONFLICT', mixed $data = null, array $headers = [])
    {
        parent::__construct(409, $code, $message, null, $data, $headers);
    }
}
