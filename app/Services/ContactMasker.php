<?php

namespace App\Services;

use IntlChar;
use InvalidArgumentException;
use Normalizer;
use UnexpectedValueException;

/**
 * Hides phone numbers, links, emails and social handles in notes and
 * messages (decision 0005 #8). Every pass reads each grapheme in a normalized
 * form (NFKC without marks or format characters, numeric symbols as digits),
 * so disguised contacts are found while the text that stays is as written.
 */
class ContactMasker
{
    public const NUMBER = '[number hidden]';

    public const LINK = '[link hidden]';

    public const EMAIL = '[email hidden]';

    public const CONTACT = '[contact hidden]';

    private const SPELLED_AT = '(?:\s*[\(\[\{]\s*(?:at|@)\s*[\)\]\}]\s*|\s+(?:at|sa)\s+|\s*@\s+|\s+@\s*)';

    private const SPELLED_DOT = '(?:\s*[\(\[\{]\s*dot\s*[\)\]\}]\s*|\s+dot\s+|\.)';

    private const PROVIDERS = '(?:gmail|yahoo|ymail|outlook|hotmail|icloud)\b';

    private const EMAIL_PATTERNS = [
        '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*/u',
        '/(?<![\p{L}\p{N}._%+-])(?!(?:me|ako|ko|kami|us|po)\s)[\p{L}\p{N}._%+-]+'.self::SPELLED_AT.'[\p{L}\p{N}-]+(?:(?:'.self::SPELLED_DOT.'|\s*\.\s*)[\p{L}\p{N}-]+)*'
            .'(?:'.self::SPELLED_DOT.'(?:com|net|org|ph|edu|gov|co|io|me)|\s*\.\s*(?:com|net|org|ph))\b(?!\/[^\s\/])/iu',
        '/(?<![\p{L}\p{N}._%+-])(?!(?:me|ako|ko|kami|us|po)\s)[\p{L}\p{N}._%+-]+'
            .'(?:(?:\s*@\s*|\s*[\(\[\{]\s*(?:at|@)\s*[\)\]\}]\s*)'.self::PROVIDERS.'(?:\s+(?:com|net|ph)\b)?|\s+(?:at|sa)\s+'.self::PROVIDERS.'\s+(?:com|net|ph)\b)/iu',
    ];

    private const LINK_END = '(?=[.,!?;:)\]\'"]*(?:\s|$))';

    private const TLDS = 'com|net|org|ph|me|ly|io|co|gl|gg|to|app|info|biz|xyz|link|ee|shop|store|online|site|page|dev';

    private const SPACED_DOT = '(?:\s*\.\s*|\s+dot\s+)';

    private const LINK_PATH = '\s*(?:\/|\bslash\b)\s*[^\s\'"\[]+';

    /** The spaced forms of the shorter TLDs need a path, so "po. To confirm" stays. */
    private const LINK_PATTERNS = [
        '/(?:\bhttps?:\/\/|\bwww\.)[^\s\'"]+?'.self::LINK_END
            .'|\b(?:[a-z0-9-]+\.)+(?:'.self::TLDS.')\b(?:\s*\/\s*[^\s\'"]*?)?'.self::LINK_END.'/iu',
        '/\b[a-z0-9-]+(?:'.self::SPACED_DOT.'[a-z0-9-]+)*'.self::SPACED_DOT.'(?:com|net|org|ph)\b(?:'.self::LINK_PATH.')?/iu',
        '/\b[a-z0-9-]+(?:'.self::SPACED_DOT.'[a-z0-9-]+)*'.self::SPACED_DOT.'(?:'.self::TLDS.')\b'.self::LINK_PATH
            .'|\b(?:t|m|wa|fb|bit)\s+(?:me|ly|com)\b'.self::LINK_PATH.'/iu',
    ];

    private const HANDLE_SEPARATOR = '[\s\p{Pd}\p{Sm}\p{So}\p{Pi}\p{Pf}\p{Ps}:\/"\'|*~#]';

    private const HANDLE = '(@?\s*[A-Za-z0-9._]{3,30})';

    /** When the first word after the platform is in NOT_HANDLES, the next word is the handle. */
    private const HANDLE_PATTERN = '/\b(?:fb|facebook|ig|insta|instagram|tiktok|messenger|telegram|tg|viber|whatsapp)\b'
        .self::HANDLE_SEPARATOR.'{0,6}(?:(?:is|ko|me|ni|po|account|acct|acc|name|username|user|handle|id|profile)(?:\s*:\s*|\s+)){0,2}'.self::HANDLE
        .'(?:'.self::HANDLE_SEPARATOR.'{1,6}'.self::HANDLE.')?/iu';

    private const BARE_HANDLE_PATTERN = '/(?<![\p{L}\p{N}_.@])@[A-Za-z0-9._]{3,30}/u';

    private const NOT_HANDLES = ['page', 'account', 'acct', 'group', 'ako', 'niya', 'nila', 'lang', 'nalang', 'only', 'call', 'chat', 'message', 'kay', 'number', 'num', 'para', 'din', 'rin', 'down', 'not', 'the', 'and', 'messenger', 'viber', 'whatsapp', 'telegram', 'facebook', 'instagram', 'tiktok', 'insta',
        'post', 'story', 'stories', 'reel', 'reels', 'live', 'video', 'vid', 'pics', 'pic', 'photo', 'nimo', 'nako', 'dili', 'home',
        'later', 'active', 'kami', 'now', 'today', 'tomorrow', 'bukas', 'ugma', 'karon',
        'username', 'user', 'handle', 'acc', 'profile'];

    private const SPELLED_DIGITS = [
        'zero' => 0, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
        'isa' => 1, 'dalawa' => 2, 'tatlo' => 3, 'apat' => 4, 'lima' => 5, 'anim' => 6, 'pito' => 7, 'walo' => 8, 'siyam' => 9,
        'usa' => 1, 'duha' => 2, 'tulo' => 3, 'upat' => 4, 'unom' => 6, 'anum' => 6,
        'sero' => 0, 'cero' => 0, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'kwatro' => 4, 'kuwatro' => 4, 'kuatro' => 4, 'cuatro' => 4,
        'singko' => 5, 'sinko' => 5, 'cinco' => 5, 'sais' => 6, 'seis' => 6, 'siyete' => 7, 'syete' => 7, 'siete' => 7,
        'otso' => 8, 'ocho' => 8, 'nuwebe' => 9, 'nueve' => 9, 'nuebe' => 9, 'nwebe' => 9, 'oh' => 0,
        'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16,
        'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19,
        'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
    ];

    private const TENS = '/(?:twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety)$/';

    private const REPEATS = ['double' => 2, 'triple' => 3];

    private const LOOK_ALIKES = ['o' => '0', 'O' => '0', 'l' => '1', 'I' => '1'];

    /** A Philippine mobile number anywhere in a run's digits beats every exclusion below. */
    private const MOBILE_BODY = '(?:63|0)?9\d{9}';

    private const MOBILE = '/(?=('.self::MOBILE_BODY.'))/';

    private const ROUND_MINUTES = ['00', '15', '30', '45'];

    private const MAX_ROUND_PRICE_DIGITS = 5;

    private const MIN_DIGITS = 7;

    /** Real digits (numerals or words) a run needs before look-alike letters count. */
    private const MIN_REAL_DIGITS = 4;

    private const MAX_GAP = 5;

    /** A run that joins pieces with a slash must be a mobile-length number, so "Lot 12/345/6789" stays. */
    private const MIN_DIGITS_ACROSS_SLASH = 10;

    private const MAX_PRICE_DIGITS = 7;

    private const MAX_TAIL_DIGITS = 11;

    /** Earlier messages are read only this far back, which keeps the cost of the join bounded. */
    private const MAX_TAIL_CHARACTERS = 160;

    public function mask(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Text is not valid UTF-8.');
        }

        try {
            foreach (self::EMAIL_PATTERNS as $pattern) {
                $text = $this->maskMatches($text, $pattern, self::EMAIL);
            }

            foreach (self::LINK_PATTERNS as $pattern) {
                $text = $this->maskMatches($text, $pattern, self::LINK);
            }

            $text = $this->replaceRanges($text, $this->numberRanges($text), 0, self::NUMBER);
            $text = $this->maskMatches($text, self::HANDLE_PATTERN, self::CONTACT, 1, self::NOT_HANDLES);

            return $this->maskMatches($text, self::BARE_HANDLE_PATTERN, self::CONTACT, 0, self::NOT_HANDLES);
        } catch (UnexpectedValueException) {
            return self::NUMBER;
        }
    }

    /**
     * Mask $text, then hide its leading digit run when it completes a number
     * begun at the end of the same sender's earlier messages ($previous,
     * oldest first).
     *
     * @param  list<string>  $previous
     */
    public function maskAcross(array $previous, string $text): string
    {
        $text = $this->mask($text);

        if ($previous === []) {
            return $text;
        }

        try {
            $before = implode("\n", $previous);

            if (mb_strlen($before) > self::MAX_TAIL_CHARACTERS) {
                $before = (string) preg_replace('/^\S*/u', '', mb_substr($before, -self::MAX_TAIL_CHARACTERS));
            }

            $prefix = $before."\n";
            $from = strlen($prefix);
            $joined = $prefix.$text;
            $lead = $this->edgeRun($text, false);
            $ranges = [];

            foreach ($this->numberRanges($joined) as [$start, $end]) {
                if ($start < $from && $end > $from && $lead !== null) {
                    $ranges[] = [$lead['units'][0]['start'], $end - $from];
                }
            }

            $tail = $this->edgeRun($before, true);

            if ($tail !== null && $lead !== null) {
                $tailUnits = $this->lastDigits($tail['units'], self::MAX_TAIL_DIGITS);
                $leadUnits = array_map(fn (array $u) => ['start' => $u['start'] + $from, 'end' => $u['end'] + $from] + $u, $lead['units']);
                $tailDigits = implode('', array_column($tailUnits, 'digits'));
                $skeleton = $tailDigits.implode('', array_column($leadUnits, 'digits'));
                $units = [...$tailUnits, ...$leadUnits];
                $crosses = array_filter($this->matchAll(self::MOBILE, $skeleton)[1], fn (array $m) => $m[1] < strlen($tailDigits) && strlen($tailDigits) < $m[1] + strlen($m[0]));
                $tokens = $crosses === [] ? [] : $this->tokens($joined);
                $unsafe = array_filter($crosses, fn (array $m) => ! $this->benign($this->spanUnits($units, $m[1], $m[1] + strlen($m[0])), $tokens, $joined));

                if ($unsafe !== []) {
                    $ranges[] = [$lead['units'][0]['start'], $lead['units'][count($lead['units']) - 1]['end']];
                }
            }
        } catch (UnexpectedValueException) {
            return self::NUMBER;
        }

        return $this->replaceRanges($text, $ranges, 0, self::NUMBER);
    }

    /**
     * The first (or last) digit run of $text when only separators lie
     * between it and that edge.
     *
     * @return array{units: list<array{start: int, end: int, digits: string, real: bool, gap: int}>, slash: bool}|null
     */
    private function edgeRun(string $text, bool $last): ?array
    {
        $runs = $this->runs($text, false);

        if ($runs === []) {
            return null;
        }

        $run = $last ? $runs[count($runs) - 1] : $runs[0];
        $outside = $last ? substr($text, $run['units'][count($run['units']) - 1]['end']) : substr($text, 0, $run['units'][0]['start']);

        foreach ($this->matchAll('/\p{L}+|\X/u', $outside)[0] as [$piece]) {
            if ($this->classify($piece, 0, [])[0] !== 'separator') {
                return null;
            }
        }

        return $run;
    }

    /**
     * The trailing units that hold the last $count digits.
     *
     * @param  list<array{start: int, end: int, digits: string, real: bool, gap: int}>  $units
     * @return list<array{start: int, end: int, digits: string, real: bool, gap: int}>
     */
    private function lastDigits(array $units, int $count): array
    {
        $kept = [];
        $digits = 0;

        foreach (array_reverse($units) as $unit) {
            if ($digits >= $count) {
                break;
            }

            array_unshift($kept, $unit);
            $digits += strlen($unit['digits']);
        }

        return $kept;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private function numberRanges(string $text): array
    {
        $ranges = [];
        $tokens = null;

        foreach ($this->runs($text, false) as $run) {
            $range = $this->trimmed($run);

            $found = $range === null ? [] : $this->matchAll(self::MOBILE, $range['skeleton'])[1];

            if ($range === null || $found === []) {
                continue;
            }

            $tokens ??= $this->tokens($text);

            foreach ($found as [$match, $at]) {
                $units = $this->spanUnits($range['units'], $at, $at + strlen($match));

                if (! $this->benign($units, $tokens, $text)) {
                    $ranges[] = $this->widen(['start' => $units[0]['start'], 'end' => $units[count($units) - 1]['end']], $text, $tokens);
                }
            }
        }

        foreach ($this->runs($text, true) as $run) {
            foreach ($this->split($run, $text) as $part) {
                $range = $this->trimmed($part);

                if ($range !== null && $range['digits'] >= self::MIN_DIGITS && $range['real'] >= self::MIN_REAL_DIGITS
                    && (! $part['slash'] || $range['digits'] >= self::MIN_DIGITS_ACROSS_SLASH)) {
                    $ranges[] = $this->widen($range, $text);
                }
            }
        }

        return $ranges;
    }

    /**
     * The run cut where a comma or plus sign is followed by a space, as in
     * "Rizal Blvd 123, 6200" or "2 + 3 + 5"; only the landline rule reads it so.
     *
     * @param  array{units: list<array{start: int, end: int, digits: string, real: bool, gap: int}>, slash: bool}  $run
     * @return list<array{units: list<array{start: int, end: int, digits: string, real: bool, gap: int}>, slash: bool}>
     */
    private function split(array $run, string $text): array
    {
        $parts = [];
        $units = [];
        $slash = false;

        foreach ($run['units'] as $unit) {
            if ($units !== []) {
                $gap = substr($text, $units[count($units) - 1]['end'], $unit['start'] - $units[count($units) - 1]['end']);

                if (preg_match('/[,+]\s/u', $gap) === 1) {
                    $parts[] = ['units' => $units, 'slash' => $slash];
                    $units = [];
                    $slash = false;
                    $unit['gap'] = 0;
                } else {
                    $slash = $slash || str_contains($gap, '/');
                }
            }

            $units[] = $unit;
        }

        $parts[] = ['units' => $units, 'slash' => $slash];

        return $parts;
    }

    /**
     * The units that hold skeleton digits $from to $to.
     *
     * @param  list<array{start: int, end: int, digits: string, real: bool, gap: int}>  $units
     * @return non-empty-list<array{start: int, end: int, digits: string, real: bool, gap: int}>
     */
    private function spanUnits(array $units, int $from, int $to): array
    {
        $span = [];
        $position = 0;

        foreach ($units as $unit) {
            $next = $position + strlen($unit['digits']);

            if ($next > $from && $position < $to) {
                $span[] = $unit;
            }

            $position = $next;
        }

        return $span === [] ? [$units[0]] : $span;
    }

    /**
     * Whether every digit of a mobile span lies in a date, a time or a single
     * price, and either the 19xx/20xx year of a date lies inside the span or
     * the times are on the quarter hour and the price is a round one, as in
     * "Available 09:00-17:00 ₱500". "09:17 12:34 ₱567" is not, and neither is
     * a span with more than one yearless date ("09/17, 12/3, 4/5, 6/7"). A number of up
     * to two digits that opens the span and ends in a comma and a space is a
     * label, as in "Purok 9, 10:00-12:00 ₱500".
     *
     * @param  non-empty-list<array{start: int, end: int, digits: string, real: bool, gap: int}>  $units
     * @param  list<array{start: int, end: int, type: string, round: bool, year: int|null, from: int, to: int}>  $tokens
     */
    private function benign(array $units, array $tokens, string $text): bool
    {
        $used = [];
        $start = $units[0]['start'];
        $end = $units[count($units) - 1]['end'];
        $label = 0;

        for ($k = 0, $digits = 0; isset($units[$k + 1]) && ($digits += strlen($units[$k]['digits'])) <= 2; $k++) {
            if (preg_match('/,\s/u', substr($text, $units[$k]['end'], $units[$k + 1]['start'] - $units[$k]['end'])) === 1) {
                $label = $k + 1;

                break;
            }
        }

        foreach ($units as $k => $unit) {
            $covering = null;

            foreach ($tokens as $i => $token) {
                if ($unit['start'] >= $token['start'] && $unit['end'] <= $token['end']) {
                    $covering = $i;

                    break;
                }
            }

            if ($covering === null && $k < $label) {
                continue;
            }

            if ($covering === null) {
                return false;
            }

            $used[$covering] = $tokens[$covering];
        }

        if (count(array_keys(array_column($used, 'type'), 'price', true)) > 1
            || count(array_filter($used, fn (array $t) => $t['type'] === 'date' && $t['year'] === null)) > 1) {
            return false;
        }

        foreach ($used as $token) {
            $year = $token['year'];

            if ($year !== null && $year >= $start && $year + 4 <= $end) {
                return true;
            }
        }

        return ! in_array(false, array_column($used, 'round'), true);
    }

    /**
     * The range grown to the whole digits of any token it cuts, and to a
     * plus sign or bracket before it.
     *
     * @param  array{start: int, end: int}  $range
     * @param  list<array{start: int, end: int, type: string, round: bool, year: int|null, from: int, to: int}>  $tokens
     * @return array{0: int, 1: int}
     */
    private function widen(array $range, string $text, array $tokens = []): array
    {
        $start = $range['start'];
        $end = $range['end'];

        foreach ($tokens as $token) {
            if ($token['from'] < $start && $start < $token['to']) {
                $start = $token['from'];
            }

            if ($token['from'] < $end && $end < $token['to']) {
                $end = $token['to'];
            }
        }

        while ($start > 0 && in_array($text[$start - 1], ['+', '('], true)) {
            $start--;
        }

        return [$start, $end];
    }

    /**
     * Digit runs: digit units joined by up to MAX_GAP separator graphemes. A
     * separator is anything but a digit or a word of two or more letters. A
     * tens word takes the unit after it ("twenty three"), and double or
     * triple repeats the next digit.
     *
     * @return list<array{units: list<array{start: int, end: int, digits: string, real: bool, gap: int}>, slash: bool}>
     */
    private function runs(string $text, bool $withExclusions): array
    {
        $excluded = $withExclusions ? $this->excludedSpans($text) : [];
        $matches = $this->matchAll('/\p{L}+|\X/u', $text);
        $runs = [];
        $run = null;
        $gap = 0;
        $slash = false;
        $tens = false;
        $repeat = null;

        foreach ($matches[0] as [$piece, $offset]) {
            [$kind, $digits, $real, $width] = $this->classify($piece, $offset, $excluded);

            if ($kind === 'digit') {
                $last = $run === null ? null : count($run['units']) - 1;

                if ($last !== null && $tens && $gap <= 1 && preg_match('/^[1-9]$/', $digits) === 1) {
                    $run['units'][$last]['digits'] = substr($run['units'][$last]['digits'], 0, -1).$digits;
                    $run['units'][$last]['end'] = $offset + strlen($piece);
                    $gap = 0;
                    $tens = false;

                    continue;
                }

                $tens = preg_match('/^\p{L}+$/u', $piece) === 1 && preg_match(self::TENS, mb_strtolower($this->normalize($piece))) === 1;
                $unit = ['start' => $repeat[1] ?? $offset, 'end' => $offset + strlen($piece), 'digits' => str_repeat($digits[0], ($repeat[0] ?? 1) - 1).$digits, 'real' => $real];
                $repeat = null;

                if ($run !== null) {
                    $run['units'][] = $unit + ['gap' => $gap];
                    $run['slash'] = $run['slash'] || $slash;
                } else {
                    $run = ['units' => [$unit + ['gap' => 0]], 'slash' => false];
                }

                $gap = 0;
                $slash = false;

                continue;
            }

            if ($kind === 'repeat' && ($run === null || $gap + $width <= self::MAX_GAP)) {
                $repeat = [self::REPEATS[mb_strtolower($this->normalize($piece))], $run === null ? $offset : null];
                $gap += $run === null ? 0 : $width;

                continue;
            }

            if ($kind === 'separator' && ($run === null ? $repeat !== null : $gap + $width <= self::MAX_GAP)) {
                $gap += $run === null ? 0 : $width;
                $slash = $slash || $piece === '/';

                continue;
            }

            if ($run !== null) {
                $runs[] = $run;
            }

            $run = null;
            $gap = 0;
            $slash = false;
            $tens = false;
            $repeat = null;
        }

        if ($run !== null) {
            $runs[] = $run;
        }

        return $runs;
    }

    /**
     * The run without look-alike letters at its edges that don't touch a digit.
     *
     * @param  array{units: list<array{start: int, end: int, digits: string, real: bool, gap: int}>, slash: bool}  $run
     * @return array{start: int, end: int, digits: int, real: int, skeleton: string, units: list<array{start: int, end: int, digits: string, real: bool, gap: int}>}|null
     */
    private function trimmed(array $run): ?array
    {
        $units = $run['units'];

        while (count($units) > 1 && ! $units[0]['real'] && $units[1]['gap'] > 0) {
            array_shift($units);
            $units[0]['gap'] = 0;
        }

        while (count($units) > 1 && ! $units[count($units) - 1]['real'] && $units[count($units) - 1]['gap'] > 0) {
            array_pop($units);
        }

        $skeleton = implode('', array_column($units, 'digits'));
        $real = array_sum(array_map(fn (array $u) => $u['real'] ? strlen($u['digits']) : 0, $units));

        return $skeleton === '' ? null : [
            'start' => $units[0]['start'],
            'end' => $units[count($units) - 1]['end'],
            'digits' => strlen($skeleton),
            'real' => $real,
            'skeleton' => $skeleton,
            'units' => $units,
        ];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $excluded
     * @return array{0: string, 1: string, 2: bool, 3: int} kind (digit, repeat, separator, other), digits, real, width
     */
    private function classify(string $piece, int $offset, array $excluded): array
    {
        foreach ($excluded as [$from, $to]) {
            if ($offset >= $from && $offset < $to) {
                return ['other', '', false, 1];
            }
        }

        if (preg_match('/^\p{L}+$/u', $piece) === 1) {
            $word = mb_strtolower($this->normalize($piece));

            if ($word === '') {
                return ['separator', '', false, 0];
            }

            if (isset(self::LOOK_ALIKES[$piece[0]]) && preg_match('/^[oOlI]{1,6}$/', $piece) === 1) {
                return ['digit', strtr($piece, self::LOOK_ALIKES), false, 1];
            }

            if (isset(self::REPEATS[$word])) {
                return ['repeat', '', false, 1];
            }

            $words = $this->spelledDigits($word);

            if ($words !== null) {
                return ['digit', $words, true, 1];
            }

            return mb_strlen($piece) === 1 ? ['separator', '', false, 1] : ['other', '', false, 1];
        }

        $normal = $this->normalize($piece);
        $digits = '';

        foreach (mb_str_split($normal) as $char) {
            $value = IntlChar::charDigitValue($char);

            if ($value >= 0 && $value <= 9) {
                $digits .= $value;
            }
        }

        if ($digits !== '') {
            return ['digit', $digits, true, 1];
        }

        return ['separator', '', false, $normal === '' ? 0 : 1];
    }

    /**
     * The digits of a word that is one number word, or several run together.
     */
    private function spelledDigits(string $word): ?string
    {
        if (isset(self::SPELLED_DIGITS[$word])) {
            return (string) self::SPELLED_DIGITS[$word];
        }

        $length = strlen($word);
        $best = [0 => ''];
        $tens = [0 => false];

        for ($i = 0; $i < $length; $i++) {
            if (! isset($best[$i])) {
                continue;
            }

            foreach (self::SPELLED_DIGITS as $name => $digit) {
                if (substr_compare($word, $name, $i, strlen($name)) === 0 && ! isset($best[$i + strlen($name)])) {
                    $best[$i + strlen($name)] = $tens[$i] && $digit >= 1 && $digit <= 9 ? substr($best[$i], 0, -1).$digit : $best[$i].$digit;
                    $tens[$i + strlen($name)] = $digit >= 20;
                }
            }
        }

        return isset($best[$length]) && strlen($best[$length]) >= 2 ? $best[$length] : null;
    }

    /**
     * NFKC without combining marks, format characters (the zero-width joiner
     * included) or the blank Hangul fillers, with numeric symbols NFKC leaves alone (❶, ➓, ⓿) as digits.
     */
    private function normalize(string $piece): string
    {
        $normal = (string) Normalizer::normalize($piece, Normalizer::FORM_KC);
        $normal = (string) preg_replace('/[\p{M}\p{Cf}\x{115F}\x{1160}\x{3164}\x{FFA0}]+/u', '', $normal);

        return (string) preg_replace_callback('/\p{No}/u', function (array $m): string {
            $value = IntlChar::getNumericValue($m[0]);

            return $value >= 0 && $value <= 20 && floor($value) === $value ? (string) (int) $value : $m[0];
        }, $normal);
    }

    /**
     * Dates, times and peso prices. A time is round on the quarter hour, a
     * price when it is a multiple of 50 of at most MAX_ROUND_PRICE_DIGITS.
     *
     * @return list<array{start: int, end: int, type: string, round: bool, year: int|null, from: int, to: int}>
     */
    private function tokens(string $text): array
    {
        $day = '(?:0?[1-9]|[12]\d|3[01])';
        $month = '(?:0?[1-9]|1[0-2])';
        $year = '(?:19|20)\d{2}';
        $time = '(?:[01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?';
        $name = '(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)';
        $patterns = [
            'date' => [
                '/\b'.$name.'(?:\.\s*|\s+)'.$day.'(?:st|nd|rd|th)?(?![\p{L}\d:])(?:,?\s+('.$year.')(?!\d))?/iu',
                '/(?<![\d\-\/.])(?:'.$month.'\/'.$day.'|'.$day.'\/'.$month.')(?![\d]|[\-\/.]\d)/u',
                '/(?<![\d\-\/.])('.$year.')-'.$month.'-'.$day.'(?![\d:]|[\-\/.]\d)/u',
                '/(?<![\d\-\/.])'.$day.'[\-\/.]'.$month.'[\-\/.]('.$year.')(?![\d]|[\-\/.]\d)/u',
                '/(?<![\d\-\/.])'.$month.'[\-\/.]'.$day.'[\-\/.]('.$year.')(?![\d]|[\-\/.]\d)/u',
            ],
            'time' => ['/(?<![\d:])'.$time.'(?![\d]|:\d)/u'],
            'price' => ['/(?:₱|\bphp\b|\bp)\s?([1-9][\d,.]*)/iu', '/(?<![\d,.])([1-9][\d,.]*)\s?(?:pesos?|php)\b/iu'],
        ];
        $tokens = [];

        foreach ($patterns as $type => $list) {
            foreach ($list as $pattern) {
                $matches = $this->matchAll($pattern, $text);

                foreach ($matches[0] as $i => [$match, $offset]) {
                    $round = true;

                    if ($type === 'time') {
                        $round = in_array(substr($match, strpos($match, ':') + 1, 2), self::ROUND_MINUTES, true);
                    } elseif ($type === 'price') {
                        $digits = (string) preg_replace('/\D/', '', $matches[1][$i][0]);

                        if (strlen($digits) > self::MAX_PRICE_DIGITS) {
                            continue;
                        }

                        $round = strlen($digits) <= self::MAX_ROUND_PRICE_DIGITS && (int) $digits % 50 === 0;
                    }

                    preg_match_all('/\d/', $match, $positions, PREG_OFFSET_CAPTURE);
                    $tokens[] = ['start' => $offset, 'end' => $offset + strlen($match), 'type' => $type, 'round' => $round,
                        'year' => $type === 'date' && ($matches[1][$i][0] ?? '') !== '' ? $matches[1][$i][1] : null,
                        'from' => $offset + $positions[0][0][1], 'to' => $offset + $positions[0][count($positions[0]) - 1][1] + 1];
                }
            }
        }

        return $tokens;
    }

    /**
     * Dates, times, prices, thousands, hours with am or pm, military times
     * and year-first serials, none of which the landline rule counts. A
     * Philippine mobile number is found before these apply.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function excludedSpans(string $text): array
    {
        $tokens = array_filter($this->tokens($text), fn (array $token) => $token['type'] !== 'date' || $token['year'] !== null);
        $spans = array_map(fn (array $token) => [$token['start'], $token['end']], array_values($tokens));
        $patterns = [
            '/(?<![\d,])[1-9]\d{0,2}(?:,\d{3})+(?:\.\d+)?(?![\d,])/u',
            '/(?<![\d:])(?:1[0-2]|0?[1-9])\s?[ap]\.?m\b/iu',
            '/(?<![\d:])(?:[01]\d|2[0-3])[0-5]\dh\b/iu',
            '/(?<![\d\-\/.])(?:19|20)\d{2}-\d{1,6}(?![\d]|[\-\/.]\d)/u',
        ];

        foreach ($patterns as $pattern) {
            foreach ($this->matchAll($pattern, $text)[0] as [$match, $offset]) {
                $spans[] = [$offset, $offset + strlen($match)];
            }
        }

        return $spans;
    }

    /**
     * preg_match_all with offsets. A pattern that cannot run (a PCRE limit)
     * throws, and the caller hides the whole text rather than let a contact through.
     *
     * @return array<int, list<array{0: string, 1: int}>>
     */
    private function matchAll(string $pattern, string $subject): array
    {
        if (preg_match_all($pattern, $subject, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw new UnexpectedValueException('Text could not be read for contacts.');
        }

        return $matches;
    }

    /**
     * Find $pattern in the normalized text and replace the original graphemes
     * it covers (or those of capture $group). When that group is in $keep,
     * the next group that matched and is not is replaced instead.
     *
     * @param  list<string>  $keep
     */
    private function maskMatches(string $text, string $pattern, string $replacement, int $group = 0, array $keep = []): string
    {
        [$normal, $map] = $this->normalizedMap($text);

        $matches = $this->matchAll($pattern, $normal);
        $ranges = [];

        foreach (array_keys($matches[0]) as $i) {
            for ($g = $group; isset($matches[$g]); $g++) {
                [$match, $offset] = $matches[$g][$i];

                if ($offset < 0 || in_array(strtolower(rtrim(ltrim($match, "@ \t"), '.')), $keep, true)) {
                    continue;
                }

                $range = $this->originalRange($map, $offset, $offset + strlen($match));

                if ($range !== null) {
                    $ranges[] = $range;
                }

                break;
            }
        }

        return $this->replaceRanges($text, $ranges, 0, $replacement);
    }

    /**
     * @return array{0: string, 1: list<array{0: int, 1: int, 2: int, 3: int}>} normalized text, [normal start, normal end, original start, original end] per grapheme
     */
    private function normalizedMap(string $text): array
    {
        $matches = $this->matchAll('/\X/u', $text);
        $normal = '';
        $map = [];

        foreach ($matches[0] as [$grapheme, $offset]) {
            $piece = $this->normalize($grapheme);
            $map[] = [strlen($normal), strlen($normal) + strlen($piece), $offset, $offset + strlen($grapheme)];
            $normal .= $piece;
        }

        return [$normal, $map];
    }

    /**
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $map
     * @return array{0: int, 1: int}|null
     */
    private function originalRange(array $map, int $from, int $to): ?array
    {
        $start = null;
        $end = null;

        foreach ($map as [$normalStart, $normalEnd, $originalStart, $originalEnd]) {
            if ($normalEnd > $from && $normalStart < $to) {
                $start ??= $originalStart;
                $end = $originalEnd;
            }
        }

        return $start === null || $end === null ? null : [$start, $end];
    }

    /**
     * Replace the byte ranges that end after $from (only their part from $from
     * on), merging overlaps.
     *
     * @param  list<array{0: int, 1: int}>  $ranges
     */
    private function replaceRanges(string $text, array $ranges, int $from, string $replacement): string
    {
        usort($ranges, fn (array $a, array $b) => $a[0] <=> $b[0]);
        $merged = [];

        foreach ($ranges as [$start, $end]) {
            if ($end <= $from) {
                continue;
            }

            $start = max($start, $from);

            if ($merged !== [] && $start <= $merged[count($merged) - 1][1]) {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $end);

                continue;
            }

            $merged[] = [$start, $end];
        }

        foreach (array_reverse($merged) as [$start, $end]) {
            $text = substr($text, 0, $start).$replacement.substr($text, $end);
        }

        return $text;
    }
}
