<?php

namespace App\Services;

use App\Contracts\OtpSender;
use App\Enums\UserStatus;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\OtpExpired;
use App\Exceptions\Domain\OtpInvalid;
use App\Exceptions\Domain\OtpLocked;
use App\Models\OtpCode;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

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

    public function __construct(private readonly OtpSender $sender) {}

    /**
     * Store and send a new code. The caller always answers the same 202, so a
     * closed, deleted or platform phone silently gets nothing.
     *
     * @throws ThrottleRequestsException
     */
    public function request(string $phone, string $deviceId, string $ip): void
    {
        $this->throttle([
            ["otp:resend:{$phone}", 1, self::RESEND_SECONDS],
            ["otp:phone:{$phone}", $this->limit('otp_per_phone_hour', 3), self::HOUR],
            ["otp:device:{$deviceId}", $this->limit('otp_per_device_hour', 5), self::HOUR],
            ["otp:ip:{$ip}", $this->limit('otp_per_ip_hour', 20), self::HOUR],
        ]);

        if (! self::maySignIn($phone)) {
            return;
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        (new OtpCode)->forceFill([
            'phone' => $phone,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addSeconds(self::TTL_SECONDS),
            'consumed_at' => null,
            'ip' => $ip,
        ])->save();

        $this->sender->send($phone, $code);
    }

    /**
     * Check the latest code for the phone and mark it used. Every attempt counts
     * toward the verify limits; a wrong code also counts toward the code's lock.
     *
     * @throws ThrottleRequestsException|OtpInvalid|OtpExpired|OtpLocked
     */
    public function verify(string $phone, string $code, string $ip): void
    {
        $this->throttle([
            ["otp:verify:phone:{$phone}", $this->limit('otp_verify_per_phone_hour', 10), self::HOUR],
            ["otp:verify:ip:{$ip}", $this->limit('otp_verify_per_ip_hour', 30), self::HOUR],
        ]);

        // The failure is returned, not thrown, so the attempt count commits.
        $failure = DB::transaction(function () use ($phone, $code): ?DomainException {
            $otp = OtpCode::query()->where('phone', $phone)->orderByDesc('id')->lockForUpdate()->first();

            if ($otp === null || $otp->consumed_at !== null) {
                return new OtpInvalid(0);
            }

            if ($otp->attempts >= self::MAX_ATTEMPTS) {
                return new OtpLocked;
            }

            if (! $otp->expires_at->isFuture()) {
                return new OtpExpired;
            }

            if (! Hash::check($code, $otp->code_hash)) {
                $otp->forceFill(['attempts' => $otp->attempts + 1])->save();

                return new OtpInvalid(self::MAX_ATTEMPTS - $otp->attempts);
            }

            $otp->forceFill(['consumed_at' => now()])->save();

            return null;
        });

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * False for the platform phone and for closed or deleted accounts.
     */
    public static function maySignIn(string $phone): bool
    {
        if ($phone === config('bayanihan.platform_user_phone')) {
            return false;
        }

        $user = User::withTrashed()->where('phone', $phone)->first();

        return $user === null || (! $user->trashed() && $user->status !== UserStatus::Closed);
    }

    /**
     * Refuse with 429 and Retry-After when any limit is reached; otherwise count
     * one hit on each.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $limits  [key, max attempts, decay seconds]
     */
    private function throttle(array $limits): void
    {
        $retryAfter = null;

        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $retryAfter = max($retryAfter ?? 1, RateLimiter::availableIn($key));
            }
        }

        if ($retryAfter !== null) {
            throw new ThrottleRequestsException('Too many requests.', null, ['Retry-After' => $retryAfter]);
        }

        foreach ($limits as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }
    }

    private function limit(string $key, int $default): int
    {
        return (int) Settings::get("limits.{$key}", $default);
    }
}
