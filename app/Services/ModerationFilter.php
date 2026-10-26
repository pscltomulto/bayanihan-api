<?php

namespace App\Services;

use App\Enums\ModerationAction;
use App\Models\ModerationWord;
use Illuminate\Support\Facades\Cache;

/**
 * Keyword filter over moderation_words (decision 0004 #8): whole words and
 * phrases, case-insensitive, punctuation ignored, every language list applies.
 * A block word beats a review word.
 */
class ModerationFilter
{
    public const CACHE_KEY = 'moderation.words';

    /**
     * @param  array<string, string|null>  $fields
     */
    public function check(array $fields): ModerationResult
    {
        $texts = array_map(fn (?string $text) => $text === null ? null : self::normalize($text), $fields);
        $matched = [ModerationAction::Block->value => [], ModerationAction::Review->value => []];

        foreach ($this->words() as [$word, $action]) {
            foreach ($texts as $field => $text) {
                if ($text !== null && str_contains($text, $word)) {
                    $matched[$action][$field] = true;
                }
            }
        }

        foreach ([ModerationAction::Block->value => ModerationResult::BLOCK, ModerationAction::Review->value => ModerationResult::REVIEW] as $action => $result) {
            if ($matched[$action] !== []) {
                return new ModerationResult($result, array_values(array_filter(array_keys($fields), fn ($field) => isset($matched[$action][$field]))));
            }
        }

        return new ModerationResult(ModerationResult::CLEAN, []);
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Normalized words with their action, shared by every process through the cache store.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function words(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => ModerationWord::query()->get(['word', 'action'])
            ->map(fn (ModerationWord $word) => [self::normalize($word->word), $word->action->value])
            ->filter(fn (array $word) => trim($word[0]) !== '')
            ->values()
            ->all());
    }

    /**
     * Lower case, every run of non-letters and non-digits as one space, padded
     * with spaces, so " word " only matches whole words.
     */
    private static function normalize(string $text): string
    {
        return ' '.trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text))).' ';
    }
}
