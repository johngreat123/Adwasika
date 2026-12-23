<?php
/**
 * Base class for every error that becomes an HTTP response.
 * code = machine-readable error code (e.g. VALIDATION_FAILED), message = human text.
 */

declare(strict_types=1);

class ApiException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly mixed $errors = null,
        public readonly mixed $data = null,
        public readonly array $headers = []
    ) {
        parent::__construct($message, $status);
    }
}
