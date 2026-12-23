<?php
declare(strict_types=1);

/** HTTP 422 — The request could not be processed */
class UnprocessableException extends ApiException
{
    public function __construct(string $message = 'The request could not be processed', string $code = 'UNPROCESSABLE', mixed $data = null, array $headers = [])
    {
        parent::__construct(422, $code, $message, null, $data, $headers);
    }
}
