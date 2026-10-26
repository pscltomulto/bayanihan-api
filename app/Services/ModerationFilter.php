<?php

namespace App\Services;

use App\Enums\ModerationAction;
use App\Models\ModerationWord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Keyword filter over moderation_words (decision 0004 #8): whole words and
 * phrases, case-insensitive, punctuation ignored, every language list applies.
 * A block word beats a review word.
 *
 * Text and words are normalized the same way before matching: NFKC, format
 * characters (\p{Cf}, e.g. zero-width) removed, accents removed, lower case,
 * Cyrillic and Greek lookalikes mapped to Latin (CONFUSABLES), and every run
 * of other characters as one space. A word matches the normalized text, or
 * the text with runs of single letters joined ("s h a b u" → "shabu").
 */
class ModerationFilter
{
    public const VERSION_KEY = 'moderation.words.version';

    public const CACHE_TTL_SECONDS = 3600;

    /**
     * Lowercase lookalikes of Latin letters, applied after lower-casing. An
     * explicit table rather than ICU: Spoofchecker::getSkeleton needs PHP 8.4,
     * and Transliterator's Any-Latin maps by sound (ѕ → z), not by shape.
     *
     * @var array<string, string>
     */
    public const CONFUSABLES = [
        // Cyrillic
        'а' => 'a', 'в' => 'b', 'е' => 'e', 'ё' => 'e', 'і' => 'i', 'ї' => 'i', 'ј' => 'j', 'к' => 'k',
        'м' => 'm', 'н' => 'h', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'т' => 't', 'у' => 'y', 'х' => 'x',
        'ѕ' => 's', 'һ' => 'h', 'ԁ' => 'd', 'ԛ' => 'q', 'ԝ' => 'w', 'ү' => 'y', 'ӏ' => 'l',
        // Greek
        'α' => 'a', 'β' => 'b', 'ε' => 'e', 'η' => 'n', 'ι' => 'i', 'κ' => 'k', 'ν' => 'v', 'ο' => 'o',
        'ρ' => 'p', 'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'γ' => 'y', 'ω' => 'w',
        // Latin letters without a decomposition
        'ı' => 'i', 'ɡ' => 'g', 'ł' => 'l', 'ø' => 'o', 'đ' => 'd', 'ħ' => 'h', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe',
    ];

    /**
     * @param  array<string, string|null>  $fields
     */
    public function check(array $fields): ModerationResult
    {
        $texts = array_map(fn (?string $text) => $text === null ? null : self::forms($text), $fields);
        $matched = [ModerationAction::Block->value => [], ModerationAction::Review->value => []];

        foreach ($this->words() as [$word, $action]) {
            foreach ($texts as $field => $text) {
                if ($text !== null && (str_contains($text[0], $word) || str_contains($text[1], $word))) {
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

    /**
     * Point readers at a new cache key. A reader that loaded the old list before
     * the change stores it under the old key, which nobody reads again.
     */
    public static function flush(): void
    {
        Cache::forever(self::VERSION_KEY, (string) Str::ulid());
    }

    /**
     * Normalized words with their action, shared by every process through the
     * cache store under the current version, kept at most CACHE_TTL_SECONDS.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function words(): array
    {
        $version = Cache::get(self::VERSION_KEY);

        if (! is_string($version)) {
            self::flush();
            $version = (string) Cache::get(self::VERSION_KEY);
        }

        return Cache::remember("moderation.words.{$version}", self::CACHE_TTL_SECONDS, fn () => ModerationWord::query()->get(['word', 'action'])
            ->map(fn (ModerationWord $word) => [self::normalize($word->word), $word->action->value])
            ->filter(fn (array $word) => trim($word[0]) !== '')
            ->values()
            ->all());
    }

    /**
     * The normalized text, and the same with runs of single letters joined.
     *
     * @return array{0: string, 1: string}
     */
    private static function forms(string $text): array
    {
        $normal = self::normalize($text);
        $joined = preg_replace_callback('/(?<= )\p{L}(?: \p{L})+(?= )/u', fn (array $m) => str_replace(' ', '', $m[0]), $normal);

        return [$normal, (string) $joined];
    }

    /**
     * See the class comment. Padded with spaces, so " word " only matches whole words.
     */
    public static function normalize(string $text): string
    {
        $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        $text = (string) preg_replace('/\p{Cf}+/u', '', $text);
        $text = (string) preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($text, \Normalizer::FORM_D) ?: $text);
        $text = strtr(mb_strtolower($text), self::CONFUSABLES);

        return ' '.trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)).' ';
    }
}
