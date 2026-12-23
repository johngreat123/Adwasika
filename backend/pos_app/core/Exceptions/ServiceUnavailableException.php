<?php
declare(strict_types=1);

/** HTTP 503 — Service temporarily unavailable */
class ServiceUnavailableException extends ApiException
{
    public function __construct(string $message = 'Service temporarily unavailable', string $code = 'MAINTENANCE', mixed $data = null, array $headers = [])
    {
        parent::__construct(503, $code, $message, null, $data, $headers);
    }
}
