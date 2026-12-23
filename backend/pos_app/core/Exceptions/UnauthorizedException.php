<?php
declare(strict_types=1);

/** HTTP 401 — Authentication required */
class UnauthorizedException extends ApiException
{
    public function __construct(string $message = 'Authentication required', string $code = 'UNAUTHENTICATED', mixed $data = null, array $headers = [])
    {
        parent::__construct(401, $code, $message, null, $data, $headers);
    }
}
