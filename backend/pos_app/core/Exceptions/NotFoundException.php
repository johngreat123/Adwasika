<?php
declare(strict_types=1);

/** HTTP 404 — Not found */
class NotFoundException extends ApiException
{
    public function __construct(string $message = 'Not found', string $code = 'NOT_FOUND', mixed $data = null, array $headers = [])
    {
        parent::__construct(404, $code, $message, null, $data, $headers);
    }
}
