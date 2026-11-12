<?php

namespace App\Payments;

use App\Enums\PaymentProvider;
use Closure;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LogicException;

class PaymentGatewayManager
{
    /** @var array<string, Closure(): PaymentGateway> */
    private array $extensions = [];

    public function __construct(private readonly Container $container) {}

    /**
     * Checked on every call, so a driver swapped in with extend() is refused too.
     */
    public function for(PaymentProvider $provider): PaymentGateway
    {
        $provider->assertUsable();

        if (isset($this->extensions[$provider->value])) {
            return ($this->extensions[$provider->value])();
        }

        return match ($provider) {
            PaymentProvider::Fake => $this->container->make(FakeGateway::class),
            default => throw new LogicException("No gateway is built for the [{$provider->value}] provider yet."),
        };
    }

    public function default(): PaymentGateway
    {
        $driver = config('bayanihan.payments.driver');
        $provider = is_string($driver) ? PaymentProvider::tryFrom($driver) : null;

        if ($provider === null) {
            throw new InvalidArgumentException('Unknown payments driver ['.(is_string($driver) ? $driver : gettype($driver)).'].');
        }

        return $this->for($provider);
    }

    /**
     * @param  Closure(): PaymentGateway  $factory
     */
    public function extend(PaymentProvider $provider, Closure $factory): void
    {
        $this->extensions[$provider->value] = $factory;
    }
}
