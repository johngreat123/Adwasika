<?php
declare(strict_types=1);

/** HTTP 422 with field-level errors: ['field' => ['message', ...]]. */
class ValidationException extends ApiException
{
    public function __construct(array $errors, string $message = 'Please check the highlighted fields.')
    {
        parent::__construct(422, 'VALIDATION_FAILED', $message, $errors);
    }

    public static function field(string $field, string $message): self
    {
        return new self([$field => [$message]]);
    }
}
