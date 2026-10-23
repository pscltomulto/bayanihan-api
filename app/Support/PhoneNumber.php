<?php

namespace App\Support;

/**
 * Philippine mobile numbers: 09171234567, 9171234567, 639171234567 and
 * +639171234567 all normalise to +639171234567. Nothing else is accepted.
 */
final class PhoneNumber
{
    /**
     * Also usable as a validation rule: 'regex:'.PhoneNumber::PATTERN.
     */
    public const PATTERN = '/\A(?:\+?63|0)?(9\d{9})\z/';

    /**
     * The number in E.164, or null when it is not a Philippine mobile number.
     */
    public static function normalize(string $phone): ?string
    {
        return preg_match(self::PATTERN, $phone, $matches) === 1 ? '+63'.$matches[1] : null;
    }
}
