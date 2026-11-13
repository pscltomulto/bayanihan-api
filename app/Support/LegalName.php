<?php

namespace App\Support;

use Normalizer;

final class LegalName
{
    /**
     * Two names are the same person's when they match NFC-normalised, with
     * every run of Unicode whitespace (no-break spaces too) collapsed to one
     * space, trimmed, ignoring case.
     */
    public static function same(string $a, string $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    private static function normalize(string $name): string
    {
        // Without the intl extension names are compared unnormalised; invalid UTF-8 is left as it is.
        if (class_exists(Normalizer::class)) {
            $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        }

        return mb_strtolower(trim(preg_replace('/[\s\p{Z}]+/u', ' ', $name) ?? $name));
    }
}
