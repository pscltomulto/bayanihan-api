<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\OtpExpired;
use App\Exceptions\Domain\OtpInvalid;
use App\Exceptions\Domain\OtpLocked;
use App\Jobs\SendOtpCode;
use App\Models\OtpCode;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * Issues and checks the six-digit sign-in codes (decision 0003).
 *
 * Phones passed in are already normalised to E.164 (App\Support\PhoneNumber).
 */
class OtpService
{
    public const TTL_SECONDS = 300;

    public const RESEND_SECONDS = 60;

    public const MAX_ATTEMPTS = 5;

    private const HOUR = 3600;

    private const DAY = 86400;

    private const GLOBAL_PREFIX = 'otp:global:';

    private const IP_PREFIX = 'otp:ip:';

    private const VERIFY_IP_PREFIX = 'otp:verify:ip:';

    /**
     * Store a new code and queue its SMS. The caller always answers the same 202,
     * so a closed, deleted or platform phone silently gets nothing.
     *
     * @throws ThrottleRequestsException
     */
    public function request(#[SensitiveParameter] string $phone, string $deviceId, string $ip): void
    {
        $ipKey = self::ipBucket($ip);

        $this->throttle([
            ["otp:resend:{$phone}", 1, self::RESEND_SECONDS],
            ["otp:phone:{$phone}", $this->limit('otp_per_phone_hour', 3), self::HOUR],
            ["otp:device:{$deviceId}", $this->limit('otp_per_device_hour', 5), self::HOUR],
            [self::IP_PREFIX.$ipKey, $this->limit('otp_per_ip_hour', 20), self::HOUR],
            [self::GLOBAL_PREFIX.'hour', $this->limit('otp_global_hour', 300), self::HOUR],
            [self::GLOBAL_PREFIX.'day', $this->limit('otp_global_day', 2000), self::DAY],
        ]);

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        // Hashed before the account check so a refused phone takes as long as any other.
        $hash = Hash::make($code);

        $expiresAt = now()->addSeconds(self::TTL_SECONDS);

        if (self::maySignIn($phone)) {
            (new OtpCode)->forceFill([
                'phone' => $phone,
                'code_hash' => $hash,
                'attempts' => 0,
                'expires_at' => $expiresAt,
                'consumed_at' => null,
                'ip' => $ip,
            ])->save();
        }

        SendOtpCode::dispatch($phone, $code, $expiresAt);
    }

    /**
     * Check the latest code for the phone and mark it used. Every attempt counts
     * toward the per-IP limit; only a wrong guess against a live code counts
     * toward the per-phone limits, so nobody can lock a phone out by sending
     * codes for it while it has none.
     *
     * @throws ThrottleRequestsException|OtpInvalid|OtpExpired|OtpLocked
     */
    public function verify(#[SensitiveParameter] string $phone, #[SensitiveParameter] string $code, string $ip): void
    {
        $phoneLimits = [
            ["otp:verify-fail:phone:{$phone}", $this->limit('otp_verify_per_phone_hour', 10), self::HOUR],
            ["otp:verify-fail:phone-day:{$phone}", $this->limit('otp_verify_fail_per_phone_day', 20), self::DAY],
        ];

        foreach ($phoneLimits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw $this->tooManyRequests($key);
            }
        }

        $this->throttle([
            [self::VERIFY_IP_PREFIX.self::ipBucket($ip), $this->limit('otp_verify_per_ip_hour', 30), self::HOUR],
        ]);

        // The failure is returned, not thrown, so the attempt count commits.
        $failure = DB::transaction(function () use ($phone, $code): ?DomainException {
            $otp = OtpCode::query()->where('phone', $phone)->orderByDesc('id')->lockForUpdate()->first();

            if ($otp === null || $otp->consumed_at !== null) {
                return new OtpInvalid;
            }

            if (! $otp->expires_at->isFuture()) {
                return new OtpExpired;
            }

            if ($otp->attempts >= self::MAX_ATTEMPTS) {
                return new OtpLocked(max(1, (int) now()->diffInSeconds($otp->expires_at, absolute: false)));
            }

            if (! Hash::check($code, $otp->code_hash)) {
                $otp->forceFill(['attempts' => $otp->attempts + 1])->save();

                return new OtpInvalid(self::MAX_ATTEMPTS - $otp->attempts);
            }

            $otp->forceFill(['consumed_at' => now()])->save();

            return null;
        });

        if ($failure instanceof OtpInvalid && $failure->attemptsLeft !== null) {
            foreach ($phoneLimits as [$key, , $decay]) {
                RateLimiter::increment($key, $decay);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * False for the platform phone and for closed or deleted accounts.
     */
    public static function maySignIn(#[SensitiveParameter] string $phone): bool
    {
        if ($phone === config('bayanihan.platform_user_phone')) {
            return false;
        }

        $user = User::withTrashed()->where('phone', $phone)->first();

        return $user === null || (! $user->trashed() && $user->status !== UserStatus::Closed);
    }

    /**
     * The rate-limit key for an IP: IPv4 as is (also when written as an
     * IPv4-mapped IPv6 address), IPv6 by its /64 (one subscriber's block).
     */
    public static function ipBucket(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        $bytes = (string) inet_pton($ip);

        if (str_starts_with($bytes, str_repeat("\0", 10)."\xFF\xFF")) {
            return (string) inet_ntop(substr($bytes, 12));
        }

        $prefix = substr($bytes, 0, 8).str_repeat("\0", 8);

        return inet_ntop($prefix).'/64';
    }

    /**
     * Count one hit on each limit, in order, and stop at the first one over its
     * maximum. Increment-then-compare is atomic in the cache store, so parallel
     * requests can't all pass the same check. A refused request keeps the hits it
     * made (decision 0003): taking them back raced with other requests' hits.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $limits  [key, max attempts, decay seconds]
     */
    private function throttle(array $limits): void
    {
        foreach ($limits as [$key, $max, $decay]) {
            if (RateLimiter::increment($key, $decay) > $max) {
                if (str_starts_with($key, self::GLOBAL_PREFIX)) {
                    $this->warnGlobalCap($key, $max);
                } elseif (str_starts_with($key, self::IP_PREFIX) || str_starts_with($key, self::VERIFY_IP_PREFIX)) {
                    $this->warnIpCap($key, $max);
                }

                throw $this->tooManyRequests($key);
            }
        }
    }

    private function warnGlobalCap(string $key, int $max): void
    {
        $retryAfter = max(1, RateLimiter::availableIn($key));

        if (Cache::add("{$key}:warned", true, $retryAfter)) {
            Log::warning('otp.global_cap_tripped', ['cap' => substr($key, strlen(self::GLOBAL_PREFIX)), 'limit' => $max, 'retry_after' => $retryAfter]);
        }
    }

    /**
     * Carrier NAT puts many subscribers behind one address, so a tripped
     * per-address cap is logged (once per address group an hour) to show when
     * the settings need raising. The group is keyed, not written: no address
     * reaches the logs.
     */
    private function warnIpCap(string $key, int $max): void
    {
        $retryAfter = max(1, RateLimiter::availableIn($key));

        if (Cache::add("{$key}:warned", true, $retryAfter)) {
            Log::warning('otp.ip_cap_tripped', [
                'cap' => str_starts_with($key, self::VERIFY_IP_PREFIX) ? 'verify' : 'request',
                'group' => substr(hash_hmac('sha256', $key, hash_hmac('sha256', 'otp.ip_cap_tripped', (string) config('app.key'))), 0, 16),
                'limit' => $max,
                'retry_after' => $retryAfter,
            ]);
        }
    }

    private function tooManyRequests(string $key): ThrottleRequestsException
    {
        return new ThrottleRequestsException('Too many requests.', null, ['Retry-After' => max(1, RateLimiter::availableIn($key))]);
    }

    private function limit(string $key, int $default): int
    {
        return (int) Settings::get("limits.{$key}", $default);
    }
}
