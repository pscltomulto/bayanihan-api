<?php

namespace Tests\Support;

use App\Contracts\OtpSender;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\Otp\FakeOtpSender;
use App\Support\Settings;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

/**
 * Test-only setup for the Phase 3 auth, profile and verification tests.
 *
 * The OTP sender is replaced by a FakeOtpSender instance that captures every
 * code, so tests read the code the server generated instead of guessing it.
 */
final class AuthFixtures
{
    /** Keys of the Me resource (GET /me), in no particular order. */
    public const ME_KEYS = [
        'ulid', 'phone', 'display_name', 'photo_url', 'bio', 'language', 'barangay', 'tier', 'status',
        'suspended_reason', 'profile_complete', 'missing', 'skills', 'reverify_required', 'verification', 'stats', 'created_at',
        'can_post', 'post_blocked_reason', 'consent',
    ];

    /** Keys of GET /me stats; standing is an int and only the user themselves ever sees it. */
    public const ME_STATS_KEYS = ['rating_avg', 'rating_count', 'tasks_done', 'tasks_posted', 'standing'];

    /** Keys of the PublicUser resource (GET /users/{ulid}); an allowlist, nothing else may appear. */
    public const PUBLIC_USER_KEYS = [
        'ulid', 'display_name', 'photo_url', 'bio', 'barangay', 'verified',
        'rating_avg', 'rating_count', 'tasks_done', 'tasks_posted', 'member_since',
    ];

    /** ISO 8601 UTC without fractions, e.g. 2026-10-23T05:12:00Z. */
    public const ISO_Z = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    public const OTP_REQUEST = '/api/v1/auth/otp/request';

    public const OTP_VERIFY = '/api/v1/auth/otp/verify';

    /**
     * Seed the settings (limits) and bind a capturing OTP sender.
     */
    public static function boot(): FakeOtpSender
    {
        (new SettingSeeder)->run();
        Settings::flush();

        $sender = new FakeOtpSender;
        app()->instance(OtpSender::class, $sender);

        return $sender;
    }

    /**
     * A distinct, valid Philippine mobile number in E.164: +63917 followed by 7 digits.
     */
    public static function phone(int $n): string
    {
        return '+63917'.str_pad((string) $n, 7, '0', STR_PAD_LEFT);
    }

    /**
     * A distinct X-Device-Id value (8–100 chars).
     */
    public static function device(int $n = 1): string
    {
        return 'device-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Store an OTP row directly (for accounts the API never sends a code to).
     */
    public static function issueCode(string $phone, string $code = '123456'): OtpCode
    {
        $otp = new OtpCode;
        $otp->forceFill([
            'phone' => $phone,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(5),
            'consumed_at' => null,
            'ip' => '127.0.0.1',
        ])->save();

        return $otp;
    }

    /**
     * A plain-text Sanctum token for the user.
     */
    public static function token(User $user, string $name = 'test-phone'): string
    {
        return $user->createToken($name)->plainTextToken;
    }

    /**
     * Assert a 422 VALIDATION_FAILED response with an error on the field (or one of its items, e.g. categories.0).
     */
    public static function assertValidationError(TestResponse $response, string $field): void
    {
        assertErrorShape($response, 422, 'VALIDATION_FAILED');

        $keys = array_keys((array) $response->json('errors'));
        $matching = array_filter($keys, fn (string $key) => $key === $field || str_starts_with($key, $field.'.'));

        expect($matching)->not->toBeEmpty("Expected a validation error on [{$field}], got [".implode(', ', $keys).']');
    }

    /**
     * Assert a 429 with a positive Retry-After header and the given error code.
     */
    public static function assertThrottled(TestResponse $response, string $code = 'TOO_MANY_REQUESTS'): void
    {
        assertErrorShape($response, 429, $code);

        $retryAfter = $response->headers->get('Retry-After');
        expect($retryAfter)->not->toBeNull()
            ->and((int) $retryAfter)->toBeGreaterThan(0);
    }
}
