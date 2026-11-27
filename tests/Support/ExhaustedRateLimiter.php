<?php

namespace Tests\Support;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\RateLimiter as RateLimiterFacade;

/**
 * The application's rate limiter, with the same named limiters, except that a
 * key checked for the first time is first filled up to its maximum with real
 * hits. Every throttle:* route then answers its genuine 429 on the first
 * request, whatever its limit, without sending hundreds of requests per route.
 */
final class ExhaustedRateLimiter extends RateLimiter
{
    public static function install(): void
    {
        $original = app(RateLimiter::class);
        $limiter = new self(app('cache')->store(config('cache.limiter')));

        (function (RateLimiter $from): void {
            $this->limiters = (fn () => $this->limiters)->call($from);
        })->call($limiter, $original);

        app()->instance(RateLimiter::class, $limiter);
        RateLimiterFacade::clearResolvedInstance(RateLimiter::class);
    }

    public function tooManyAttempts($key, $maxAttempts)
    {
        while ($this->attempts($key) < $maxAttempts) {
            $this->hit($key, 60);
        }

        return parent::tooManyAttempts($key, $maxAttempts);
    }
}
