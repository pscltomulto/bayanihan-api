<?php

namespace App\Providers;

use App\Models\AdminUser;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

/**
 * Console sign-in (decision 0008, Q2–Q4): Fortify on the admin guard with
 * Inertia pages. Inactive staff are refused with the same message as a
 * wrong password, so the form never tells which accounts exist.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Fortify::loginView(fn () => Inertia::render('Admin/Auth/Login'));
        Fortify::twoFactorChallengeView(fn () => Inertia::render('Admin/Auth/TwoFactorChallenge'));
        Fortify::confirmPasswordView(fn () => Inertia::render('Admin/Auth/ConfirmPassword'));

        Fortify::authenticateUsing(function (Request $request): ?AdminUser {
            $staff = AdminUser::query()->where('email', (string) $request->input('email'))->first();
            // Hashing for an unknown email too keeps the answer time the same.
            $valid = Hash::check((string) $request->input('password'), $staff?->password ?? Hash::make(Str::random(32)));

            return $valid && $staff?->active ? $staff : null;
        });

        Event::listen(function (Login $event): void {
            if ($event->guard === 'admin' && $event->user instanceof AdminUser) {
                $event->user->forceFill(['last_login_at' => now()])->save();
            }
        });

        RateLimiter::for('admin-login', fn (Request $request) => Limit::perMinute(5)
            ->by('admin-login:'.Str::lower((string) $request->input('email')).'|'.$request->ip()));

        RateLimiter::for('admin-two-factor', fn (Request $request) => Limit::perMinute(5)
            ->by('admin-two-factor:'.$request->session()->get('login.id')));
    }
}
