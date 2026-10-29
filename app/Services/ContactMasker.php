<?php

namespace App\Services;

use InvalidArgumentException;
use Normalizer;

/**
 * Hides phone numbers, links, emails and social handles in notes and
 * messages (decision 0005 #8). The number pass reads each piece of the text in
 * a normalized form (NFKC, any decimal digit, O/l/I next to digits, spelled-out
 * digits), so disguised numbers are found while the rest of the text stays as
 * written.
 */
class ContactMasker
{
    public const NUMBER = '[number hidden]';

    public const LINK = '[link hidden]';

    public const EMAIL = '[email hidden]';

    public const CONTACT = '[contact hidden]';

    private const EMAIL_PATTERN = '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+/u';

    private const SPELLED_AT = '(?:\s*[\(\[\{]\s*at\s*[\)\]\}]\s*|\s+at\s+)';

    private const SPELLED_DOT = '(?:\s*[\(\[\{]\s*dot\s*[\)\]\}]\s*|\s+dot\s+|\.)';

    private const DISGUISED_EMAIL_PATTERN = '/[\p{L}\p{N}._%+-]+'.self::SPELLED_AT.'[\p{L}\p{N}-]+(?:'.self::SPELLED_DOT.'[\p{L}\p{N}-]+)*'.self::SPELLED_DOT.'(?:com|net|org|ph|edu|gov|co|io|me)\b/iu';

    private const LINK_END = '(?=[.,!?;:)\]\'"]*(?:\s|$))';

    private const LINK_PATTERN = '/(?:\bhttps?:\/\/|\bwww\.)[^\s\'"]+?'.self::LINK_END
        .'|\b(?:[a-z0-9-]+\.)+(?:com|net|org|ph|me|ly|io|co|gl|gg|to|app|info|biz|xyz|link)\b(?:\/[^\s\'"]*?)?'.self::LINK_END.'/iu';

    private const HANDLE_PATTERN = '/\b(fb|ig|viber|whatsapp|telegram|tg|messenger)\b(\s*[:-]?\s*)(@?[A-Za-z0-9._]{3,30})/iu';

    private const NOT_HANDLES = ['page', 'account', 'acct', 'group', 'ako', 'niya', 'nila', 'lang', 'nalang', 'only', 'call', 'chat', 'message', 'kay', 'number', 'num', 'para', 'din', 'rin', 'messenger', 'viber', 'whatsapp', 'telegram'];

    /** Spans that look like numbers but are dates, times, prices or thousands. */
    private const NOT_PHONES = [
        '/\d{4}-\d{1,2}-\d{1,2}(?:[T ]\d{1,2}:\d{2}(?::\d{2})?)?/u',
        '/(?<!\d)\d{1,2}[-\/.]\d{1,2}[-\/.]\d{2,4}(?!\d)/u',
        '/(?<!\d)\d{1,2}:\d{2}(?!\d)/u',
        '/(?:₱|\bphp\b|\bp)\s?\d[\d,.]*/iu',
        '/\d[\d,.]*\s?(?:pesos?|php)\b/iu',
        '/(?<![\d,])\d{1,3}(?:,\d{3})+(?:\.\d+)?(?![\d,])/u',
    ];

    private const SPELLED_DIGITS = [
        'zero' => 0, 'sero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
        'isa' => 1, 'dalawa' => 2, 'tatlo' => 3, 'apat' => 4, 'lima' => 5, 'anim' => 6, 'pito' => 7, 'walo' => 8, 'siyam' => 9,
        'usa' => 1, 'duha' => 2, 'tulo' => 3, 'upat' => 4, 'unom' => 6,
        'uno' => 1, 'dos' => 2, 'tres' => 3, 'kwatro' => 4, 'kuwatro' => 4, 'kuatro' => 4, 'singko' => 5, 'sinko' => 5, 'sais' => 6, 'seis' => 6,
        'siyete' => 7, 'syete' => 7, 'otso' => 8, 'ocho' => 8, 'nuwebe' => 9, 'nueve' => 9,
    ];

    private const MIN_DIGITS = 7;

    /** Real digits (numerals or words) a run needs before look-alike letters count. */
    private const MIN_REAL_DIGITS = 4;

    private const MAX_GAP = 5;

    /** A run that joins pieces with a slash must be a mobile-length number, so "Lot 12/345/6789" stays. */
    private const MIN_DIGITS_ACROSS_SLASH = 10;

    public function mask(string $text): string
    {
        $this->ensureUtf8($text);

        $text = $this->replace(self::EMAIL_PATTERN, fn () => self::EMAIL, $text);
        $text = $this->replace(self::DISGUISED_EMAIL_PATTERN, fn () => self::EMAIL, $text);
        $text = $this->replace(self::LINK_PATTERN, fn () => self::LINK, $text);
        $text = $this->maskNumbers($text, 0);

        return $this->replace(self::HANDLE_PATTERN, function (array $m): string {
            return in_array(strtolower(ltrim($m[3], '@')), self::NOT_HANDLES, true) ? $m[0] : $m[1].$m[2].self::CONTACT;
        }, $text);
    }

    /**
     * Mask $text, then hide the part of it that completes a number begun in the
     * same sender's earlier messages ($previous, oldest first).
     *
     * @param  list<string>  $previous
     */
    public function maskAcross(array $previous, string $text): string
    {
        $text = $this->mask($text);

        if ($previous === []) {
            return $text;
        }

        $prefix = implode("\n", $previous)."\n";

        return substr($this->maskNumbers($prefix.$text, strlen($prefix)), strlen($prefix));
    }

    /**
     * Replace every number run in $text that ends after byte $from. Only the
     * part of a run from $from on is replaced.
     */
    private function maskNumbers(string $text, int $from): string
    {
        foreach (array_reverse($this->numberRuns($text)) as [$start, $end]) {
            if ($end <= $from) {
                continue;
            }

            $start = max($start, $from);
            $text = substr($text, 0, $start).self::NUMBER.substr($text, $end);
        }

        return $text;
    }

    /**
     * @return list<array{0: int, 1: int}> byte ranges of the numbers to hide
     */
    private function numberRuns(string $text): array
    {
        $excluded = $this->excludedSpans($text);
        preg_match_all('/\p{L}+|\X/u', $text, $matches, PREG_OFFSET_CAPTURE);

        $runs = [];
        $run = null;
        $gap = 0;
        $slash = false;

        foreach ($matches[0] as [$piece, $offset]) {
            $unit = $this->classify($piece, $offset, $excluded);

            if ($unit['kind'] === 'digit') {
                if ($run !== null) {
                    $run['units'][] = $unit + ['gap' => $gap];
                    $run['slash'] = $run['slash'] || $slash;
                } else {
                    $runs[] = $run;
                    $run = ['units' => [$unit + ['gap' => 0]], 'slash' => false];
                }

                $gap = 0;
                $slash = false;

                continue;
            }

            if ($unit['kind'] === 'separator' && $run !== null) {
                $gap += $unit['width'];
                $slash = $slash || $piece === '/';

                if ($gap <= self::MAX_GAP) {
                    continue;
                }
            }

            $runs[] = $run;
            $run = null;
            $gap = 0;
            $slash = false;
        }

        $runs[] = $run;
        $ranges = [];

        foreach (array_filter($runs) as $candidate) {
            $range = $this->hiddenRange($candidate, $text);

            if ($range !== null) {
                $ranges[] = $range;
            }
        }

        return $ranges;
    }

    /**
     * @param  array{units: list<array{kind: string, start: int, end: int, digits: int, real: bool, gap: int}>, slash: bool}  $run
     * @return array{0: int, 1: int}|null
     */
    private function hiddenRange(array $run, string $text): ?array
    {
        $units = $run['units'];

        // Look-alike letters at the edges count only when they touch a digit.
        while (count($units) > 1 && ! $units[0]['real'] && $units[1]['gap'] > 0) {
            array_shift($units);
            $units[0]['gap'] = 0;
        }

        while (count($units) > 1 && ! $units[count($units) - 1]['real'] && $units[count($units) - 1]['gap'] > 0) {
            array_pop($units);
        }

        $digits = array_sum(array_column($units, 'digits'));
        $real = array_sum(array_map(fn (array $u) => $u['real'] ? $u['digits'] : 0, $units));

        if ($digits < self::MIN_DIGITS || $real < self::MIN_REAL_DIGITS || ($run['slash'] && $digits < self::MIN_DIGITS_ACROSS_SLASH)) {
            return null;
        }

        $start = $units[0]['start'];
        $end = $units[count($units) - 1]['end'];

        while ($start > 0 && in_array($text[$start - 1], ['+', '('], true)) {
            $start--;
        }

        return [$start, $end];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $excluded
     * @return array{kind: string, start: int, end: int, digits: int, real: bool, width: int}
     */
    private function classify(string $piece, int $offset, array $excluded): array
    {
        $unit = ['kind' => 'other', 'start' => $offset, 'end' => $offset + strlen($piece), 'digits' => 0, 'real' => false, 'width' => 1];

        foreach ($excluded as [$from, $to]) {
            if ($offset >= $from && $offset < $to) {
                return $unit;
            }
        }

        if (preg_match('/^\p{L}+$/u', $piece) === 1) {
            $word = mb_strtolower($piece);

            if (isset(self::SPELLED_DIGITS[$word])) {
                return ['kind' => 'digit', 'digits' => 1, 'real' => true] + $unit;
            }

            if (preg_match('/^[oOlI]{1,6}$/', $piece) === 1) {
                return ['kind' => 'digit', 'digits' => strlen($piece), 'real' => false] + $unit;
            }

            return $unit;
        }

        $normal = preg_replace('/\p{M}+/u', '', (string) Normalizer::normalize($piece, Normalizer::FORM_KC));

        if ($normal !== null && $normal !== '' && preg_match('/^\p{Nd}+$/u', $normal) === 1) {
            return ['kind' => 'digit', 'digits' => (int) preg_match_all('/\p{Nd}/u', $normal), 'real' => true] + $unit;
        }

        if (preg_match('/^\p{Cf}+$/u', $piece) === 1) {
            return ['kind' => 'separator', 'width' => 0] + $unit;
        }

        if (preg_match('/^[\s\x{00A0}\x{2000}-\x{200A}\x{202F}\x{3000}\-\x{2010}-\x{2015}.()_,\/|+~*]$/u', $piece) === 1) {
            return ['kind' => 'separator'] + $unit;
        }

        return $unit;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function excludedSpans(string $text): array
    {
        $spans = [];

        foreach (self::NOT_PHONES as $pattern) {
            preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$match, $offset]) {
                $spans[] = [$offset, $offset + strlen($match)];
            }
        }

        return $spans;
    }

    private function ensureUtf8(string $text): void
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Text is not valid UTF-8.');
        }
    }

    /**
     * @param  callable(array<int, string>): string  $callback
     */
    private function replace(string $pattern, callable $callback, string $text): string
    {
        $result = preg_replace_callback($pattern, $callback, $text);

        if ($result === null) {
            throw new InvalidArgumentException('Text could not be masked.');
        }

        return $result;
    }
}
