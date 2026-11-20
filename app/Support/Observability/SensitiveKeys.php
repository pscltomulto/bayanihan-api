<?php

namespace App\Support\Observability;

/**
 * The one scrub list (decision 0010) used by Sentry, the log processor and
 * Pulse: a value under one of these keys never leaves the process.
 */
final class SensitiveKeys
{
    public const KEYS = [
        'phone', 'legal_name', 'birth_date', 'code', 'otp', 'password', 'password_confirmation', 'current_password', 'token',
        'access_token', 'fcm_token', 'authorization', 'cookie', 'x-xsrf-token', 'idempotency-key', 'account_number', 'account_name',
        'id_image_path', 'selfie_path', 'image', 'photo', 'photos', 'lat', 'lng', 'latitude', 'longitude', 'exact_location',
        'location', 'address_note', 'payload', 'two_factor_secret', 'two_factor_recovery_codes', 'recovery_code',
        'coordinates', 'point',
    ];

    /**
     * Any key holding phone or token, or ending in _lat or _lng (phone_number, refresh_token, pin_lat).
     */
    public const PATTERN = '[a-z0-9_.-]*(?:phone|token)[a-z0-9_.-]*|[a-z0-9_.-]*_(?:lat|lng)';

    public static function matches(string $key): bool
    {
        $key = strtolower($key);

        return in_array($key, self::KEYS, true) || preg_match('/\A(?:'.self::PATTERN.')\z/', $key) === 1;
    }
}
