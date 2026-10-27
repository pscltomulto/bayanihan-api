<?php

namespace App\Services;

use App\Enums\ModerationAction;
use App\Models\ModerationWord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Keyword filter over moderation_words (decision 0004 #8): whole words and
 * phrases, case-insensitive, punctuation ignored, every language list applies.
 * A block word beats a review word.
 *
 * Text and words are folded alike: invalid UTF-8 is refused, then NFKC, every
 * format character (\p{Cf}) removed, accents removed, upper-case lookalikes
 * mapped, lower case, lower-case lookalikes mapped. A word then matches when
 * any of these forms holds it:
 * - the words of the text ("sha-bu" reads "sha bu");
 * - each space-separated chunk with its inner punctuation removed ("sha-bu" → "shabu");
 * - a single letter or run of single letters joined to the word before or
 *   after it, as a whole word ("shab u", "s habu" → "shabu");
 * - anywhere inside a joined run of two or more single letters ("buy a s h a b u").
 * Plain words are never glued to each other, so "class" never matches "ass".
 */
class ModerationFilter
{
    public const VERSION_KEY = 'moderation.words.version';

    public const CACHE_TTL_SECONDS = 3600;

    /**
     * Upper-case lookalikes of Latin capitals, mapped before lower-casing so
     * that, for example, a Greek capital Eta reads as H, not as Greek eta.
     *
     * @var array<string, string>
     */
    public const UPPER_CONFUSABLES = [
        // Greek
        'Α' => 'A', 'Β' => 'B', 'Ε' => 'E', 'Ζ' => 'Z', 'Η' => 'H', 'Ι' => 'I', 'Κ' => 'K', 'Μ' => 'M',
        'Ν' => 'N', 'Ο' => 'O', 'Ρ' => 'P', 'Τ' => 'T', 'Υ' => 'Y', 'Χ' => 'X',
        // Cyrillic
        'А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P',
        'С' => 'C', 'Т' => 'T', 'У' => 'Y', 'Х' => 'X', 'Ѕ' => 'S', 'І' => 'I', 'Ј' => 'J', 'Һ' => 'H',
        'Ԁ' => 'D', 'Ԛ' => 'Q', 'Ԝ' => 'W', 'Ү' => 'Y', 'Ӏ' => 'I',
        // Armenian
        'Օ' => 'O', 'Ս' => 'U',
    ];

    /**
     * Lower-case lookalikes of Latin letters, applied after lower-casing. An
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
        'ρ' => 'p', 'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'γ' => 'y', 'ω' => 'w', 'μ' => 'u', 'ϲ' => 'c', 'ϳ' => 'j',
        // Armenian
        'օ' => 'o', 'ս' => 'u', 'հ' => 'h', 'ց' => 'g', 'ո' => 'n', 'զ' => 'q',
        // Latin small capitals
        'ᴀ' => 'a', 'ʙ' => 'b', 'ᴄ' => 'c', 'ᴅ' => 'd', 'ᴇ' => 'e', 'ꜰ' => 'f', 'ɢ' => 'g', 'ʜ' => 'h',
        'ɪ' => 'i', 'ᴊ' => 'j', 'ᴋ' => 'k', 'ʟ' => 'l', 'ᴍ' => 'm', 'ɴ' => 'n', 'ᴏ' => 'o', 'ᴘ' => 'p',
        'ʀ' => 'r', 'ꜱ' => 's', 'ᴛ' => 't', 'ᴜ' => 'u', 'ᴠ' => 'v', 'ᴡ' => 'w', 'ʏ' => 'y', 'ᴢ' => 'z',
        // Other Latin letters without a decomposition
        'ı' => 'i', 'ɩ' => 'i', 'ɑ' => 'a', 'ɡ' => 'g', 'ł' => 'l', 'ø' => 'o', 'đ' => 'd', 'ħ' => 'h',
        'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe',
    ];

    /**
     * @param  array<string, string|null>  $fields
     */
    public function check(array $fields): ModerationResult
    {
        $texts = array_map(fn (?string $text) => $text === null ? null : self::forms($text), $fields);
        $matched = [ModerationAction::Block->value => [], ModerationAction::Review->value => []];

        foreach ($this->words() as [$word, $action]) {
            foreach ($texts as $field => $forms) {
                if ($forms !== null && self::holds($forms, $word)) {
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
     * @param  array{padded: list<string>, runs: list<string>}  $forms
     * @param  string  $word  normalized, padded with spaces
     */
    private static function holds(array $forms, string $word): bool
    {
        foreach ($forms['padded'] as $form) {
            if (str_contains($form, $word)) {
                return true;
            }
        }

        $bare = trim($word);

        if (! str_contains($bare, ' ')) {
            foreach ($forms['runs'] as $run) {
                if (str_contains($run, $bare)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The forms a word is matched against; see the class comment.
     *
     * @return array{padded: list<string>, runs: list<string>}
     */
    private static function forms(string $text): array
    {
        $folded = self::fold($text);
        $words = self::split($folded);

        $glued = array_map(fn (string $chunk) => self::replace('/[^\p{L}\p{N}]+/u', '', $chunk), preg_split('/\s+/u', $folded) ?: []);

        $runs = [];
        $joined = [];
        $count = count($words);

        for ($i = 0; $i < $count; $i++) {
            if (! self::isLetter($words[$i])) {
                continue;
            }

            $start = $i;
            while ($i + 1 < $count && self::isLetter($words[$i + 1])) {
                $i++;
            }
            $run = implode('', array_slice($words, $start, $i - $start + 1));

            if ($i > $start) {
                $runs[] = $run;
            }
            if ($start > 0) {
                $joined[] = $words[$start - 1].$run;
            }
            if ($i + 1 < $count) {
                $joined[] = $run.$words[$i + 1];
            }
        }

        return [
            'padded' => [' '.implode(' ', $words).' ', ' '.implode(' ', $glued).' ', ' '.implode(' ', $joined).' '],
            'runs' => $runs,
        ];
    }

    /**
     * The folded words of a moderation word, padded with spaces, as stored in the cache.
     */
    private static function normalize(string $text): string
    {
        return ' '.implode(' ', self::split(self::fold($text))).' ';
    }

    /**
     * @return list<string> the runs of letters and digits
     */
    private static function split(string $folded): array
    {
        return array_values(array_filter(explode(' ', self::replace('/[^\p{L}\p{N}]+/u', ' ', $folded)), fn (string $word) => $word !== ''));
    }

    private static function isLetter(string $word): bool
    {
        return mb_strlen($word) === 1 && preg_match('/^\p{L}$/u', $word) === 1;
    }

    /**
     * @throws InvalidArgumentException on text that is not valid UTF-8 (fail closed)
     */
    private static function fold(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('The text is not valid UTF-8.');
        }

        $text = (string) \Normalizer::normalize($text, \Normalizer::FORM_KC);
        $text = self::replace('/\p{Cf}+/u', '', $text);
        $text = self::replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($text, \Normalizer::FORM_D));

        return strtr(mb_strtolower(strtr($text, self::UPPER_CONFUSABLES)), self::CONFUSABLES);
    }

    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject) ?? throw new InvalidArgumentException('The text could not be read.');
    }
}
