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
    ];

    public static function matches(string $key): bool
    {
        return in_array(strtolower($key), self::KEYS, true);
    }
}
