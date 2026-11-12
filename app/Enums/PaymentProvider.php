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
     * Environments where the fake provider may run; any other name (production, prod, live, ...) is refused.
     */
    private const FAKE_ENVIRONMENTS = ['local', 'testing', 'staging'];

    /**
     * Throws when this provider may not be used in the given environment
     * (default: the app's). The fake provider runs only in FAKE_ENVIRONMENTS.
     */
    public function assertUsable(?string $environment = null): void
    {
        $environment ??= (string) app()->environment();

        if (! $this->isUsable($environment)) {
            throw new LogicException("The fake payment provider cannot be used in the [{$environment}] environment.");
        }
    }

    public function isUsable(?string $environment = null): bool
    {
        return $this !== self::Fake || in_array($environment ?? (string) app()->environment(), self::FAKE_ENVIRONMENTS, true);
    }
}
