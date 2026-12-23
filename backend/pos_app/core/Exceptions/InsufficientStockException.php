<?php
declare(strict_types=1);

/** HTTP 409 INSUFFICIENT_STOCK listing the short lines. */
class InsufficientStockException extends ApiException
{
    public function __construct(public readonly array $lines, string $message = 'Not enough stock for one or more items.')
    {
        parent::__construct(409, 'INSUFFICIENT_STOCK', $message, null, ['lines' => $lines]);
    }
}
