<?php

namespace App\Exceptions\Domain;

class PaymentProviderUnavailable extends DomainException
{
    public function __construct(string $message = 'The payment provider could not be reached. Please try again.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'PAYMENT_PROVIDER_UNAVAILABLE';
    }

    public function status(): int
    {
        return 502;
    }
}
