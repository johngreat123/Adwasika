<?php
declare(strict_types=1);

/** HTTP 402 — Your subscription has expired. Please renew to continue. */
class PaymentRequiredException extends ApiException
{
    public function __construct(string $message = 'Your subscription has expired. Please renew to continue.', string $code = 'SUBSCRIPTION_EXPIRED', mixed $data = null, array $headers = [])
    {
        parent::__construct(402, $code, $message, null, $data, $headers);
    }
}
