<?php
declare(strict_types=1);

/** HTTP 429 with Retry-After. */
class RateLimitException extends ApiException
{
    public function __construct(int $retryAfter, string $message = 'Too many attempts. Please wait and try again.', string $code = 'RATE_LIMITED', mixed $data = null)
    {
        $retryAfter = max(1, $retryAfter);
        parent::__construct(429, $code, $message, null, array_merge(['retry_after' => $retryAfter], (array) $data), ['Retry-After' => (string) $retryAfter]);
    }
}
