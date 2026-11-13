<?php

namespace App\Support;

final class LegalName
{
    /**
     * Two names are the same person's when they match trimmed, with runs of
     * spaces collapsed, ignoring case.
     */
    public static function same(string $a, string $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    private static function normalize(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)));
    }
}
