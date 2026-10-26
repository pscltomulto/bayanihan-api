<?php

namespace App\Services;

/**
 * The outcome of ModerationFilter::check(): clean, review or block, and the
 * fields that hold a word of that action. Never the word itself.
 */
final class ModerationResult
{
    public const CLEAN = 'clean';

    public const REVIEW = 'review';

    public const BLOCK = 'block';

    /**
     * @param  self::CLEAN|self::REVIEW|self::BLOCK  $action
     * @param  list<string>  $fields
     */
    public function __construct(
        public readonly string $action,
        public readonly array $fields,
    ) {}
}
