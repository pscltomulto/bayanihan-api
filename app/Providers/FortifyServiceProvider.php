<?php

namespace App\Providers;

use App\Models\AdminUser;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Responses\LogoutResponse;
use RuntimeException;

/**
 * Console sign-in (decision 0008, Q2–Q4): Fortify on the admin guard. Inactive staff are refused with the same message as a
 * wrong password, so the form never tells which accounts exist.
 */
class FortifyServiceProvider extends ServiceProvider
{
    private const DUMMY_HASH_KEY = 'admin-login:dummy-hash';

    public function register(): void
    {
        $this->app->singleton(LogoutResponseContract::class, fn () => new class extends LogoutResponse
        {
            public function toResponse($request)
            {
                Inertia::clearHistory();

                return parent::toResponse($request);
            }
        });
    }

    public function boot(): void
    {
        // The console is the only cookie-session surface; over plain http its session cookie could be read off the wire.
        if ($this->app->isProduction() && config('session.secure') !== true) {
            throw new RuntimeException('SESSION_SECURE_COOKIE must be true in production.');
        }

        Fortify::authenticateUsing(function (Request $request): ?AdminUser {
            $staff = AdminUser::query()->where('email', (string) $request->input('email'))->first();
            // An unknown email is checked against a stored dummy hash: one hash check either way, so the answer time is the same.
            $valid = Hash::check((string) $request->input('password'), $staff->password ?? $this->dummyHash());

            return $valid && $staff?->active ? $staff : null;
        });

        Event::listen(function (Login $event): void {
            if ($event->guard === 'admin' && $event->user instanceof AdminUser) {
                $event->user->forceFill(['last_login_at' => now()])->save();
                session()->put(AdminUser::SESSION_VERSION_KEY, $event->user->session_version);
            }
        });

        RateLimiter::for('admin-login', fn (Request $request) => [
            Limit::perMinute(5)->by('admin-login:'.Str::lower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perHour(20)->by('admin-login-hour:'.Str::lower((string) $request->input('email')).'|'.$request->ip()),
        ]);

        RateLimiter::for('admin-two-factor', fn (Request $request) => [
            Limit::perMinute(5)->by('admin-two-factor:'.$request->session()->get('login.id')),
            Limit::perDay(20)->by('admin-two-factor-day:'.$request->session()->get('login.id')),
        ]);

        RateLimiter::for('admin-confirm-password', fn (Request $request) => Limit::perMinute(5)
            ->by('admin-confirm-password:'.$request->user('admin')?->getAuthIdentifier()));
    }

    private function dummyHash(): string
    {
        $hash = Cache::get(self::DUMMY_HASH_KEY);

        if (! is_string($hash) || Hash::needsRehash($hash)) {
            $hash = Hash::make(Str::random(40));
            Cache::forever(self::DUMMY_HASH_KEY, $hash);
        }

        return $hash;
    }
}
