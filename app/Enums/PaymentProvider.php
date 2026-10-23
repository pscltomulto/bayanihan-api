<?php

namespace App\Enums;

use LogicException;

enum PaymentProvider: string
{
    case Paymongo = 'paymongo';
    case Xendit = 'xendit';

    /**
     * The FakeGateway driver used until a real provider is wired (decision 0001 #12).
     */
    case Fake = 'fake';

    /**
     * Throws when this provider may not be used in the given environment
     * (default: the app's). The fake provider is never allowed in production.
     */
    public function assertUsable(?string $environment = null): void
    {
        $environment ??= (string) app()->environment();

        if ($this === self::Fake && $environment === 'production') {
            throw new LogicException('The fake payment provider cannot be used in production.');
        }
    }
}
