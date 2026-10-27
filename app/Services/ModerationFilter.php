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
 *
 * Text and words are folded alike (fold()): invalid UTF-8 is refused, then NFKC,
 * apostrophes removed ("it's" → "its"), format characters and other invisible
 * fillers removed, accents removed, lookalike letters mapped to Latin, lower case.
 *
 * Two tiers (lead decision, fix round 3):
 * - The plain words of the folded text. A word or phrase found here gets its
 *   own action: block or review.
 * - Derived forms, which glue pieces of text back together. They also glue
 *   ordinary words now and then, so a match here only ever holds the task for
 *   review, whatever the word's action:
 *   - each space-separated chunk with its inner punctuation removed ("sha-bu");
 *   - runs of two or more single letters joined ("s h a b u"), in place and as
 *     a run that a word may sit anywhere inside ("buy a s h a b u");
 *   - two neighbouring tokens joined ("sha bu", "shab u", "s habu"), unless one
 *     of them is a lone "a", "i" or "o", which are words in English, Filipino
 *     and Cebuano ("put a" stays apart from "puta");
 *   - three neighbouring tokens joined when one is a single letter and neither
 *     end is a lone "a", "i" or "o" ("sh a bu", "sh ab u");
 *   - a token that mixes Latin with another script after folding.
 * A derived form is matched as a whole word (or, for phrases, as the text with
 * that one join made), never as a substring, except inside a run of single
 * letters. So "class" never matches "ass".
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
        // Cherokee (small letters are upper-cased first, see fold())
        'Ꭺ' => 'A', 'Ᏼ' => 'B', 'Ꮯ' => 'C', 'Ꭰ' => 'D', 'Ꭼ' => 'E', 'Ꮐ' => 'G', 'Ꮋ' => 'H', 'Ꭵ' => 'I',
        'Ꭻ' => 'J', 'Ꮶ' => 'K', 'Ꮮ' => 'L', 'Ꮇ' => 'M', 'Ꮲ' => 'P', 'Ꮪ' => 'S', 'Ꮥ' => 'S', 'Ꭲ' => 'T',
        'Ꮩ' => 'V', 'Ꮃ' => 'W', 'Ꮤ' => 'W', 'Ꮓ' => 'Z', 'Ꮒ' => 'H', 'Ꮟ' => 'B',
        // Lisu
        'ꓮ' => 'A', 'ꓐ' => 'B', 'ꓚ' => 'C', 'ꓓ' => 'D', 'ꓰ' => 'E', 'ꓝ' => 'F', 'ꓖ' => 'G', 'ꓧ' => 'H',
        'ꓲ' => 'I', 'ꓙ' => 'J', 'ꓗ' => 'K', 'ꓡ' => 'L', 'ꓟ' => 'M', 'ꓠ' => 'N', 'ꓳ' => 'O', 'ꓑ' => 'P',
        'ꓣ' => 'R', 'ꓢ' => 'S', 'ꓔ' => 'T', 'ꓴ' => 'U', 'ꓦ' => 'V', 'ꓪ' => 'W', 'ꓫ' => 'X', 'ꓬ' => 'Y', 'ꓜ' => 'Z',
        // Coptic
        'Ⲁ' => 'A', 'Ⲃ' => 'B', 'Ⲥ' => 'C', 'Ⲉ' => 'E', 'Ⲏ' => 'H', 'Ⲓ' => 'I', 'Ⲕ' => 'K', 'Ⲙ' => 'M',
        'Ⲛ' => 'N', 'Ⲟ' => 'O', 'Ⲣ' => 'P', 'Ⲧ' => 'T', 'Ⲭ' => 'X', 'Ⲩ' => 'Y',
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
        'ѕ' => 's', 'һ' => 'h', 'ԁ' => 'd', 'ԛ' => 'q', 'ԝ' => 'w', 'ү' => 'y', 'ӏ' => 'l', 'ъ' => 'b', 'ь' => 'b',
        // Greek
        'α' => 'a', 'β' => 'b', 'ε' => 'e', 'η' => 'n', 'ι' => 'i', 'κ' => 'k', 'ν' => 'v', 'ο' => 'o',
        'ρ' => 'p', 'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'γ' => 'y', 'ω' => 'w', 'μ' => 'u', 'ϲ' => 'c', 'ϳ' => 'j',
        // Armenian
        'օ' => 'o', 'ս' => 'u', 'հ' => 'h', 'ց' => 'g', 'ո' => 'n', 'զ' => 'q',
        // Coptic
        'ⲁ' => 'a', 'ⲥ' => 'c', 'ⲉ' => 'e', 'ⲓ' => 'i', 'ⲕ' => 'k', 'ⲟ' => 'o', 'ⲣ' => 'p', 'ⲭ' => 'x',
        // Latin small capitals
        'ᴀ' => 'a', 'ʙ' => 'b', 'ᴄ' => 'c', 'ᴅ' => 'd', 'ᴇ' => 'e', 'ꜰ' => 'f', 'ɢ' => 'g', 'ʜ' => 'h',
        'ɪ' => 'i', 'ᴊ' => 'j', 'ᴋ' => 'k', 'ʟ' => 'l', 'ᴍ' => 'm', 'ɴ' => 'n', 'ᴏ' => 'o', 'ᴘ' => 'p',
        'ʀ' => 'r', 'ꜱ' => 's', 'ᴛ' => 't', 'ᴜ' => 'u', 'ᴠ' => 'v', 'ᴡ' => 'w', 'ʏ' => 'y', 'ᴢ' => 'z',
        // Other Latin letters without a decomposition
        'ı' => 'i', 'ɩ' => 'i', 'ɑ' => 'a', 'ɡ' => 'g', 'ł' => 'l', 'ø' => 'o', 'đ' => 'd', 'ħ' => 'h', 'ʂ' => 's', 'ꞩ' => 's',
        'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe',
    ];

    /**
     * Single letters that are words in English, Filipino or Cebuano; never glued
     * to a neighbouring token on their own.
     */
    private const WORD_LETTERS = ['a', 'i', 'o'];

    /**
     * Fold, then strip: format characters and the invisible fillers and
     * selectors that are not format characters (Hangul fillers, grapheme
     * joiner, Khmer and Mongolian invisibles, variation selectors, shorthand
     * format controls, tags).
     */
    private const INVISIBLE = '/[\p{Cf}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{034F}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{FE00}-\x{FE0F}\x{1BCA0}-\x{1BCA3}\x{E0000}-\x{E0FFF}]+/u';

    /**
     * @param  array<string, string|null>  $fields
     */
    public function check(array $fields): ModerationResult
    {
        $texts = array_map(fn (?string $text) => $text === null ? null : self::forms($text), $fields);
        $block = [];
        $review = [];

        foreach ($texts as $field => $forms) {
            if ($forms !== null && $forms['mixed']) {
                $review[$field] = true;
            }
        }

        foreach ($this->words() as [$word, $action]) {
            foreach ($texts as $field => $forms) {
                $tier = $forms === null ? null : self::holds($forms, $word);

                if ($tier === ModerationResult::BLOCK && $action === ModerationAction::Block->value) {
                    $block[$field] = true;
                } elseif ($tier !== null) {
                    $review[$field] = true;
                }
            }
        }

        foreach ([ModerationResult::BLOCK => $block, ModerationResult::REVIEW => $review] as $result => $matched) {
            if ($matched !== []) {
                return new ModerationResult($result, array_values(array_filter(array_keys($fields), fn ($field) => isset($matched[$field]))));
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
     * Where the word is found: in the plain words (BLOCK tier), only in a
     * derived form (REVIEW tier), or nowhere (null).
     *
     * @param  array{plain: string, derived: list<string>, joins: array<string, true>, runs: list<string>, mixed: bool}  $forms
     * @param  string  $word  normalized, padded with spaces
     */
    private static function holds(array $forms, string $word): ?string
    {
        if (str_contains($forms['plain'], $word)) {
            return ModerationResult::BLOCK;
        }

        $bare = trim($word);

        if (! str_contains($bare, ' ')) {
            if (isset($forms['joins'][$bare])) {
                return ModerationResult::REVIEW;
            }

            foreach ($forms['runs'] as $run) {
                if (str_contains($run, $bare)) {
                    return ModerationResult::REVIEW;
                }
            }

            return null;
        }

        foreach ($forms['derived'] as $form) {
            if (str_contains($form, $word)) {
                return ModerationResult::REVIEW;
            }
        }

        return null;
    }

    /**
     * The forms a word is matched against; see the class comment.
     *
     * @return array{plain: string, derived: list<string>, joins: array<string, true>, runs: list<string>, mixed: bool}
     */
    private static function forms(string $text): array
    {
        $folded = self::fold($text);
        $words = self::split($folded);
        $glued = array_values(array_filter(array_map(fn (string $chunk) => self::replace('/[^\p{L}\p{N}]+/u', '', $chunk), preg_split('/\s+/u', $folded) ?: []), fn (string $chunk) => $chunk !== ''));

        [$tokens, $runs] = self::collapseRuns($words);
        $joins = array_fill_keys([...$glued, ...array_filter($tokens, fn (string $token) => in_array($token, $runs, true))], true);
        $derived = [' '.implode(' ', $glued).' ', ' '.implode(' ', $tokens).' '];
        $count = count($tokens);

        foreach ([2, 3] as $size) {
            for ($i = 0; $i + $size <= $count; $i++) {
                $window = array_slice($tokens, $i, $size);

                if (self::joinable($window)) {
                    $joins[implode('', $window)] = true;
                    $derived[] = ' '.implode(' ', [...array_slice($tokens, 0, $i), implode('', $window), ...array_slice($tokens, $i + $size)]).' ';
                }
            }
        }

        return [
            'plain' => ' '.implode(' ', $words).' ',
            'derived' => $derived,
            'joins' => $joins,
            'runs' => $runs,
            'mixed' => array_filter($words, fn (string $word) => preg_match('/\p{Latin}/u', $word) === 1 && preg_match('/(?!\p{Latin})\p{L}/u', $word) === 1) !== [],
        ];
    }

    /**
     * The words with each run of two or more single letters joined into one
     * token, and the list of those joined runs.
     *
     * @param  list<string>  $words
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function collapseRuns(array $words): array
    {
        $tokens = [];
        $runs = [];
        $count = count($words);

        for ($i = 0; $i < $count; $i++) {
            $end = $i;
            while (self::isLetter($words[$end]) && $end + 1 < $count && self::isLetter($words[$end + 1])) {
                $end++;
            }

            if ($end > $i) {
                $runs[] = $tokens[] = implode('', array_slice($words, $i, $end - $i + 1));
                $i = $end;
            } else {
                $tokens[] = $words[$i];
            }
        }

        return [$tokens, $runs];
    }

    /**
     * Whether neighbouring tokens may be glued: two tokens unless one is a lone
     * a/i/o; three tokens when one is a single letter and neither end is a lone a/i/o.
     *
     * @param  list<string>  $window
     */
    private static function joinable(array $window): bool
    {
        $wordLetter = fn (string $token) => in_array($token, self::WORD_LETTERS, true);

        if (count($window) === 2) {
            return ! $wordLetter($window[0]) && ! $wordLetter($window[1]);
        }

        return ! $wordLetter($window[0]) && ! $wordLetter($window[2])
            && array_filter($window, fn (string $token) => self::isLetter($token)) !== [];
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
        $text = self::replace(self::INVISIBLE, '', $text);
        $text = self::replace("/['\x{2019}]+/u", '', $text);
        $text = self::replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($text, \Normalizer::FORM_D));
        $text = (string) preg_replace_callback('/[\x{AB70}-\x{ABBF}]/u', fn (array $m) => mb_strtoupper($m[0]), $text);

        return strtr(mb_strtolower(strtr($text, self::UPPER_CONFUSABLES)), self::CONFUSABLES);
    }

    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject) ?? throw new InvalidArgumentException('The text could not be read.');
    }
}
