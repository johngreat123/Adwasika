<?php
declare(strict_types=1);

/** HTTP 400 — Bad request */
class BadRequestException extends ApiException
{
    public function __construct(string $message = 'Bad request', string $code = 'BAD_REQUEST', mixed $data = null, array $headers = [])
    {
        parent::__construct(400, $code, $message, null, $data, $headers);
    }
}
