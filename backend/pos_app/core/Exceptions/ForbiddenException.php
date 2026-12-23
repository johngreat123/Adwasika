<?php
declare(strict_types=1);

/** HTTP 403 — You do not have permission to do this */
class ForbiddenException extends ApiException
{
    public function __construct(string $message = 'You do not have permission to do this', string $code = 'FORBIDDEN', mixed $data = null, array $headers = [])
    {
        parent::__construct(403, $code, $message, null, $data, $headers);
    }
}
