<?php

use App\Services\ContactMasker;

dataset('phone numbers', [
    '11 digits' => ['09170001234'],
    'spaces' => ['0917 000 1234'],
    'dashes' => ['0917-000-1234'],
    'dots' => ['0917.000.1234'],
    'plus 63 with spaces' => ['+63 917 000 1234'],
    'plus 63 joined' => ['+639170001234'],
    '63 without plus' => ['639170001234'],
    '10 digits' => ['9170001234'],
    'every digit spaced' => ['0 9 1 7 0 0 0 1 2 3 4'],
    'landline with area code' => ['(035) 422-0000'],
    'landline with a space' => ['422 0000'],
    'seven digits' => ['4220000'],
]);

dataset('links', [
    'https with a path' => ['https://example.com/x'],
    'http on a .ph domain' => ['http://x.ph'],
    'www host' => ['www.example.com'],
    'fb.com profile' => ['fb.com/ben.s.dgte'],
    'facebook.com profile' => ['facebook.com/ben'],
    'messenger short link' => ['m.me/ben'],
    'whatsapp link, whole token' => ['wa.me/639170001234'],
    'telegram link' => ['t.me/ben'],
    'bit.ly short link' => ['bit.ly/abc'],
]);

dataset('emails', [
    'gmail' => ['ben.s@gmail.com'],
    'plus tag on a .com.ph domain' => ['ana_r+jobs@yahoo.com.ph'],
]);

dataset('text left alone', [
    'peso amount' => ['₱1,500'],
    'points amount' => ['1500 points'],
    'time of day' => ['7:30am'],
    'ISO date' => ['2026-10-29'],
    'slashed date' => ['10/29/2026'],
    'purok' => ['Purok 3'],
    'counts' => ['2 sedans, 1 van'],
    'six digits' => ['123456'],
    'Filipino sentence' => ['Hugas ng kotse sa Rizal Boulevard'],
    'empty string' => [''],
    'emoji text' => ["Salamat po \u{1F44D}\u{1F3FD} \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"],
]);

it('replaces the phone number :dataset with [number hidden]', function (string $number) {
    expect((new ContactMasker)->mask($number))->toBe('[number hidden]');
})->with('phone numbers');

it('replaces the link :dataset with [link hidden]', function (string $link) {
    expect((new ContactMasker)->mask($link))->toBe('[link hidden]');
})->with('links');

it('replaces the email :dataset with [email hidden]', function (string $email) {
    expect((new ContactMasker)->mask($email))->toBe('[email hidden]');
})->with('emails');

it('leaves :dataset unchanged', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe($text);
})->with('text left alone');

it('masks only the number inside a sentence', function () {
    expect((new ContactMasker)->mask('Text me 0917 000 1234 po'))->toBe('Text me [number hidden] po');
});

it('masks a number, a link and an email in one text', function () {
    $masked = (new ContactMasker)->mask('Call 0917-000-1234, email ben.s@gmail.com or open fb.com/ben.s.dgte today');

    expect($masked)->toBe('Call [number hidden], email [email hidden] or open [link hidden] today');
});

it('hides an email as an email, not as a link inside it', function () {
    expect((new ContactMasker)->mask('ben@yahoo.com.ph'))->toBe('[email hidden]');
});

it('does not join digits across a slash, so two short numbers stay', function () {
    expect((new ContactMasker)->mask('Lot 12/345/6789'))->toBe('Lot 12/345/6789');
});

it('keeps an ISO date next to a hidden number', function () {
    expect((new ContactMasker)->mask('2026-10-29 at 0917 000 1234'))->toBe('2026-10-29 at [number hidden]');
});

it('masks every number when a text has several', function () {
    expect((new ContactMasker)->mask('0917 000 1234 or 0918 111 2222'))->toBe('[number hidden] or [number hidden]');
});

it('refuses text that is not valid UTF-8', function () {
    (new ContactMasker)->mask("Hugas ng kotse \xC3\x28");
})->throws(InvalidArgumentException::class);

/*
| Fix round 1 (code M3, security M3): the number pass reads a normalized copy
| (NFKC, every decimal digit, look-alike letters next to digits, spelled-out
| digits in English, Tagalog, Cebuano and the Spanish numbers used locally),
| lets letters touch a number, and allows separators of up to 5 characters.
*/

dataset('disguised phone numbers', [
    'fullwidth digits' => ["Text \u{FF10}\u{FF19}\u{FF11}\u{FF17} \u{FF10}\u{FF10}\u{FF10} \u{FF11}\u{FF12}\u{FF13}\u{FF14} po", 'Text [number hidden] po'],
    'Arabic-Indic digits' => ["\u{0660}\u{0669}\u{0661}\u{0667}\u{0660}\u{0660}\u{0660}\u{0661}\u{0662}\u{0663}\u{0664}", '[number hidden]'],
    'keycap digits' => ["0\u{FE0F}\u{20E3}9\u{FE0F}\u{20E3}1\u{FE0F}\u{20E3}7\u{FE0F}\u{20E3} 000 1234", '[number hidden]'],
    'letter O for zero' => ['O917 OOO 1234', '[number hidden]'],
    'letters l and I for one' => ['09l7 000 I234', '[number hidden]'],
    'letters touching both ends' => ['call09170001234now', 'call[number hidden]now'],
    'underscores' => ['0917_000_1234', '[number hidden]'],
    'commas' => ['0917,000,1234', '[number hidden]'],
    'pipes' => ['0917|000|1234', '[number hidden]'],
    'slashes, eleven digits' => ['0917/000/1234', '[number hidden]'],
    'no-break spaces' => ["0917\u{00A0}000\u{00A0}1234", '[number hidden]'],
    'wide gaps' => ['0917 - - 000 - - 1234', '[number hidden]'],
    'English words' => ['zero nine one seven zero zero zero one two three four', '[number hidden]'],
    'Tagalog words' => ['sero siyam isa pito sero sero sero isa dalawa tatlo apat', '[number hidden]'],
    'Cebuano words' => ['sero siyam usa pito sero sero sero usa duha tulo upat', '[number hidden]'],
    'Spanish numbers' => ['sero nuwebe uno siyete sero sero sero uno dos tres kwatro', '[number hidden]'],
    'mixed words and digits' => ['09 one 7 zero zero zero 1 2 three 4', '[number hidden]'],
    'two numbers in a row' => ['0917 000 1234 0918 111 2222', '[number hidden]'],
]);

it('hides a disguised number (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('disguised phone numbers');

dataset('look-alike text left alone', [
    'ISO date and time' => ['2026-10-29 10:30'],
    'ISO date and time with seconds' => ['2026-10-29T10:30:00'],
    'day-month-year' => ['29-10-2026'],
    'day/month/year' => ['29/10/2026'],
    'date then time' => ['10/29/2026 7:30'],
    'price in pesos' => ['1500000 pesos'],
    'price with php' => ['PHP 1500000'],
    'price with the peso sign' => ['₱1500000'],
    'thousands separators' => ['1,500,000'],
    'counting in words' => ['isa, dalawa, tatlo'],
    'a common word' => ['Isa lang po ang kotse, walo ang upuan.'],
    'lol' => ['lol 2 sedans'],
    'Lot number' => ['Lot 12/345/6789'],
]);

it('leaves look-alike text alone (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe($text);
})->with('look-alike text left alone');

dataset('disguised emails', [
    'at and dot words' => ['ben at gmail dot com', '[email hidden]'],
    'bracketed' => ['ben[at]gmail[dot]com', '[email hidden]'],
    'parenthesised' => ['ben (at) yahoo (dot) com (dot) ph', '[email hidden]'],
    'in a sentence' => ['Email ben.s at gmail dot com po', 'Email [email hidden] po'],
]);

it('hides a disguised email (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('disguised emails');

it('leaves a plain "at" sentence alone', function () {
    expect((new ContactMasker)->mask('Meet at the gate at 7am'))->toBe('Meet at the gate at 7am');
});

dataset('social handles', [
    'fb with a colon' => ['fb: ben.s.dgte', 'fb: [contact hidden]'],
    'ig with an at sign' => ['ig @benny_dgte', 'ig [contact hidden]'],
    'telegram' => ['Telegram benreyes', 'Telegram [contact hidden]'],
    'tg' => ['tg @benr', 'tg [contact hidden]'],
    'messenger' => ['messenger: ben.reyes.77', 'messenger: [contact hidden]'],
    'viber name' => ['viber benreyes', 'viber [contact hidden]'],
]);

it('hides a social handle (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('social handles');

it('keeps the platform word when no handle follows', function () {
    expect((new ContactMasker)->mask('May fb page po kami'))->toBe('May fb page po kami')
        ->and((new ContactMasker)->mask('Add mo ako sa fb'))->toBe('Add mo ako sa fb');
});

it('ends a quoted link at the quote', function () {
    expect((new ContactMasker)->mask("Open 'bit.ly/abc' po"))->toBe("Open '[link hidden]' po");
});

it('masks the part of a newer message that completes a number split across messages', function () {
    $masker = new ContactMasker;

    expect($masker->maskAcross(['0917 00'], '01234 po'))->toBe('[number hidden] po')
        ->and($masker->maskAcross(['zero nine', 'one seven zero'], 'zero zero one two'))->toBe('[number hidden]')
        ->and($masker->maskAcross(['Kaya ko po'], 'Bukas 7am'))->toBe('Bukas 7am')
        ->and($masker->maskAcross([], 'Text 0917 000 1234'))->toBe('Text [number hidden]');
});

/*
| Fix round 2 (code M3 re-review): every string below must be masked.
*/

dataset('round 2 numbers', [
    'zero-width joiners between digits' => ["0\u{200D}9\u{200D}1\u{200D}7\u{200D}1\u{200D}2\u{200D}3\u{200D}4\u{200D}5\u{200D}6\u{200D}7"],
    'negative circled sans-serif digits' => ['➓➒➀➆➀➁➂➃➄➅➆'],
    'circled digits with ⓿ and ❶' => ['⓿❾❶❼❶❷❸❹❺❻❼'],
    'parenthesised digits' => ['⑼⑴⑺⑴⑵⑶⑷⑸⑹⑺'],
    'digits with a full stop' => ['⒐⒈⒎⒈⒉⒊⒋⒌⒍⒎'],
    'colons' => ['0917:123:4567'],
    'hashes' => ['0917#123#4567'],
    'semicolons' => ['0917;123;4567'],
    'equals signs' => ['0917=123=4567'],
    'apostrophes' => ["0917'123'4567"],
    'emoji' => ['0917😀123😀4567'],
    'single letters' => ['0917 x 123 x 4567'],
    'mobile before php' => ['09171234567 php'],
    'mobile before pesos' => ['09171234567 pesos'],
    'mobile glued to php' => ['0917.123.4567php'],
    'P before a mobile' => ['P09171234567'],
    'p and commas' => ['p 0917,123,4567'],
    'peso sign and dots' => ['₱0917.123.4567'],
    'thousands-style mobile' => ['09,171,234,567'],
    'date-style dashes' => ['09-17-1234-567'],
    'date-style slashes' => ['09/17/1234/567'],
    'ISO-style dashes' => ['0917-12-34-567'],
    'time-style colons' => ['09:17:12:34:567'],
    'run-together English words' => ['zeronineoneseven onetwothree fourfivesixseven'],
    'Spanish words with cero, nuebe and siete' => ['cero nuebe uno siete uno dos tres cuatro cinco seis siete'],
]);

it('hides a round 2 number (:dataset)', function (string $text) {
    $masked = (new ContactMasker)->mask($text);

    expect($masked)->toContain('[number hidden]')
        ->and(preg_replace('/\[number hidden\]/', '', $masked))->not->toMatch('/\p{Nd}{3}/u');
})->with('round 2 numbers');

it('keeps the price, time and date in an ordinary sentence', function () {
    $text = 'bayad 1,500 pesos sa 3:00 pm 2026-10-30';

    expect((new ContactMasker)->mask($text))->toBe($text);
});

it('joins digit skeletons across messages, so a leading letter does not break the number', function () {
    expect((new ContactMasker)->maskAcross(['0917 12'], 'x 34567'))->toBe('x [number hidden]');
});

dataset('round 2 handles', [
    'my fb is' => ['my fb is juandc88', 'my fb is [contact hidden]'],
    'fb ko' => ['fb ko juandc88', 'fb ko [contact hidden]'],
    'FB slash' => ['FB/juandc88', 'FB/[contact hidden]'],
    'facebook' => ['facebook juandc88', 'facebook [contact hidden]'],
    'insta' => ['insta juandc88', 'insta [contact hidden]'],
    'instagram' => ['instagram juandc88', 'instagram [contact hidden]'],
    'tiktok' => ['tiktok juandc88', 'tiktok [contact hidden]'],
    'bare at handle' => ['add me @juandc88', 'add me [contact hidden]'],
]);

it('hides a round 2 handle (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 2 handles');

it('keeps filler phrases after a platform name (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe($text);
})->with(['fb ko lang', 'ig na lang po', 'May fb page po kami', 'my fb is down']);

dataset('round 2 emails and links', [
    'email without a TLD' => ['juan.delacruz88@gmail', '[email hidden]'],
    'yahoo without a TLD' => ['x@yahoo', '[email hidden]'],
    'fullwidth at and dot' => ['juan＠gmail．com', '[email hidden]'],
    'fullwidth link' => ['ｆａｃｅｂｏｏｋ．ｃｏｍ/x', '[link hidden]'],
    'spaced dots' => ['facebook . com / x', '[link hidden]'],
    'dot and slash words' => ['facebook dot com slash x', '[link hidden]'],
]);

it('hides a round 2 email or link (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 2 emails and links');

/*
| Fix round 3 (both reviews, MEDIUM over-masking; security L1): a run made only
| of well-formed dates, times and at most one price keeps a mobile-shaped
| skeleton when it holds a dated year, or when its times are on the quarter
| hour and its price is round. A mobile without its leading 0 counts.
*/

dataset('round 3 kept', [
    'date and time' => ['Start 09/15/2026 10:30'],
    'time range and price' => ['Available 09:00-17:00 ₱500'],
    'times and pesos' => ['09:00 - 12:00 300 pesos'],
    'month name, year and hour' => ['Oct 30, 2026 3pm'],
    'month name without a comma' => ['Oct 30 2026 9am'],
    'day range' => ['Oct 30-31, 2026'],
    'military times' => ['0800H-1700H'],
    'house number and ZIP' => ['Rizal Blvd 123, 6200'],
    'year and serial' => ['ID 2026-0001'],
    'model year and engine' => ['model 2019, 150cc'],
    'a sum' => ['2 + 3 + 5 + 10 + 12'],
    'question with a time' => ['Can you come at 09:00?'],
    'budget and hours' => ['Budget is ₱1,500, ok for 2 hrs?'],
    'lot number' => ['Lot 12 sa Daro'],
]);

it('keeps dates, times and prices (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe($text);
})->with('round 3 kept');

dataset('round 3 masked', [
    'times and a price adding up to a mobile' => ['09:17 12:34 ₱567', '[number hidden]'],
    'ISO-style dashes' => ['0917-12-34-567', '[number hidden]'],
    'date-style dashes' => ['09-17-1234-567', '[number hidden]'],
    'mobile before a price' => ['0917-123-4567 1,500 pesos', '[number hidden] 1,500 pesos'],
    'no leading 0, thousands' => ['9,171,234,567', '[number hidden]'],
    'no leading 0, pesos' => ['917-123-4567 pesos', '[number hidden] pesos'],
    'no leading 0, three prices' => ['₱917 ₱123 ₱4567', '₱[number hidden]'],
    'no leading 0, times' => ['9:17 12:34 5:67', '[number hidden]'],
]);

it('hides a mobile number among dates, times and prices (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 3 masked');

dataset('round 3 messages kept', [
    'a time, then a price and a date' => [['Pwede ko 09:00 bukas?'], '₱1,500 ok, Oct 30 2026?'],
    'weights and hours, then a price, a purok and a year' => [['10 kilos ok?', 'alas 9 ko abot'], 'bayad 1500, Purok 3, 2026'],
    'prices and times' => [['bayad 500', 'oras 09:00'], 'mga 12:00 ₱800'],
    'a question, a budget, a lot' => [['Can you come at 09:00?', 'Budget is ₱1,500, ok for 2 hrs?'], 'Lot 12 sa Daro'],
    'a date, then its time' => [['Start 09/15/2026'], '10:30 ok'],
]);

it('keeps a message whose numbers only add up to a mobile with earlier ones (:dataset)', function (array $previous, string $text) {
    expect((new ContactMasker)->maskAcross($previous, $text))->toBe($text);
})->with('round 3 messages kept');

it('joins the end of the previous message even when an earlier one held a mobile', function () {
    expect((new ContactMasker)->maskAcross(['09170001234', '0918 12'], '. . . x 34567'))->toBe('. . . x [number hidden]');
});

it('keeps ordinary words after a platform name (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe($text);
})->with(['ig story', 'ig reel', 'fb post nako', 'fb live later', 'tiktok video', 'insta pics', 'whatsapp nimo', 'fb ko dili active', '@home ko']);

dataset('round 3 emails', [
    'spaces around the at sign' => ['juandc88 @ gmail.com'],
    'space after the at sign' => ['juandc88@ gmail.com'],
    'space before the at sign' => ['juandc88 @gmail.com'],
    'bracketed at sign' => ['juandc88 (@) gmail.com'],
    'sa and dot' => ['juandc88 sa gmail dot com'],
    'at and a dotted domain' => ['juandc88 at gmail.com'],
]);

it('hides a round 3 email (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe('[email hidden]');
})->with('round 3 emails');

it('keeps a place or a time after sa, at or @ (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe($text);
})->with(['Kita ta sa Daro', 'Meet at 3pm', 'Kita ta @ 3pm']);

it('reads a link after sa or at as a link, not an email', function () {
    expect((new ContactMasker)->mask('Message me sa fb.com/ben.s.dgte'))->toBe('Message me sa [link hidden]')
        ->and((new ContactMasker)->mask('see me at bit.ly/abc'))->toBe('see me at [link hidden]');
});

dataset('round 3 handles', [
    'arrow' => ['fb -> juandc88', 'fb -> [contact hidden]'],
    'equals sign' => ['IG = juandc88', 'IG = [contact hidden]'],
    'em dash' => ['fb — juandc88', 'fb — [contact hidden]'],
    'arrow emoji' => ['IG ➡️ juandc88', 'IG ➡️ [contact hidden]'],
    'quoted' => ['fb "juandc88"', 'fb "[contact hidden]"'],
    'parenthesised' => ['fb (juandc88)', 'fb ([contact hidden])'],
    'colon and a spaced at sign' => ['fb: @ juandc88', 'fb: [contact hidden]'],
    'two fillers' => ['fb ko po juandc88', 'fb ko po [contact hidden]'],
    'account ko' => ['fb account ko juandc88', 'fb account ko [contact hidden]'],
    'a stoplist word first' => ['fb lang juandc88', 'fb lang [contact hidden]'],
]);

it('hides a round 3 handle (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 3 handles');

it('keeps a sentence that only mentions a platform (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe($text);
})->with(['Nakita ko sa fb. Then I called.', 'May fb page kami', 'fb ko lang.', 'fb live now', 'ig story bukas']);

dataset('round 3 number words', [
    'teens and tens' => ['zero nine seventeen one twenty three forty five sixty seven'],
    'oh for zero, grouped' => ['oh nine one seven, one two three, forty five, six seven'],
    'double' => ['zero nine one seven double one two three four five six'],
    'triple' => ['zero nine one seven triple one two three four five'],
    'run-together tens' => ['zeronine seventeen onetwentythree fortyfive sixtyseven'],
]);

it('hides a number written with teens, tens or repeats (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe('[number hidden]');
})->with('round 3 number words');

it('keeps a sentence with double or triple in it', function () {
    expect((new ContactMasker)->mask('Double check po, triple room 2'))->toBe('Double check po, triple room 2');
});

dataset('Hangul fillers', [
    'U+3164' => ["0917\u{3164}\u{3164}123\u{3164}\u{3164}4567"],
    'U+115F' => ["0917\u{115F}123\u{115F}4567"],
    'U+1160' => ["0917\u{1160}123\u{1160}4567"],
    'U+FFA0' => ["0917\u{FFA0}123\u{FFA0}4567"],
]);

it('reads a Hangul filler as nothing (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe('[number hidden]');
})->with('Hangul fillers');

dataset('round 3 links', [
    'spaced short link' => ['bit . ly / abc123', '[link hidden]'],
    'space for the dot' => ['t me/juandc88', '[link hidden]'],
    'dot me slash' => ['fb dot me slash juandc88', '[link hidden]'],
]);

it('hides a round 3 link (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 3 links');

it('keeps a sentence whose next word after a full stop is a TLD', function () {
    expect((new ContactMasker)->mask('Salamat po. To confirm, go to/from Daro'))->toBe('Salamat po. To confirm, go to/from Daro');
});

it('hides the whole text when the number pass cannot run its patterns', function () {
    $jit = (string) ini_get('pcre.jit');
    $limit = (string) ini_get('pcre.backtrack_limit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');

    try {
        $masked = (new ContactMasker)->mask('Text 09171234567');
        $across = (new ContactMasker)->maskAcross(['0917 12'], '34567');
    } finally {
        ini_set('pcre.jit', $jit);
        ini_set('pcre.backtrack_limit', $limit);
    }

    expect($masked)->toBe('[number hidden]')
        ->and($across)->toBe('[number hidden]');
});

/*
| Fix round 4 (security M1): a date keeps a mobile-shaped run only when its
| 19xx/20xx year lies inside every mobile number found in the run.
*/

dataset('round 4 dated mobiles', [
    'ISO date before times and a price' => ['2026-10-30 09:17 12:34 ₱567', '2026-10-30 [number hidden]'],
    'month-first date before times and a price' => ['10/30/2026 09:17 12:34 ₱567', '10/30/2026 [number hidden]'],
    'day-first date in a sentence' => ['Sched 30/10/2026 09:17 12:34 ₱567 ok?', 'Sched 30/10/2026 [number hidden] ok?'],
    'dotted date before times' => ['30.10.2026 9:05 12:34 5:07', '30.10.2026 [number hidden]'],
    'mobile inside the date' => ['2026-09-17 12:34 ₱567', '[number hidden]'],
    'mobile inside the date, then a price and a time' => ['2026-09-17 ₱9876 5:43', '[number hidden]'],
]);

it('hides a mobile number that a date does not hold its year inside (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 4 dated mobiles');

it('hides the end of a mobile number begun after a date in an earlier message', function () {
    expect((new ContactMasker)->maskAcross(['Sched 2026-10-30 09:17'], '12:34 ₱567'))->toBe('[number hidden]');
});

dataset('round 4 spaced-dot emails', [
    'spaces around both' => ['juandc88 @ gmail . com'],
    'space before the dot' => ['juandc88@ gmail .com'],
    'space after the dot' => ['juandc88 @ gmail. com'],
    'sa and a spaced dot' => ['juandc88 sa gmail . com'],
    'at and a spaced dot' => ['juandc88 at gmail . com'],
]);

it('hides the whole email when its dot is spaced (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe('[email hidden]');
})->with('round 4 spaced-dot emails');

it('keeps a sentence after at or sa whose next sentence starts with a short TLD', function () {
    expect((new ContactMasker)->mask('I am at home. Me and Ben will go'))->toBe('I am at home. Me and Ben will go')
        ->and((new ContactMasker)->mask('Kita ta sa Daro. Co-workers ko sila'))->toBe('Kita ta sa Daro. Co-workers ko sila');
});

/*
| Fix round 4 (code M3): only the digits of the mobile number found are read
| as dates, times and prices, a month name with a day is a date, and a hidden
| number takes in the whole of any date, time or price it cuts.
*/

dataset('round 4 kept', [
    'month name and day before a time range' => ['Oct 31 9:00-12:00 ₱500'],
    'month name, day and comma' => ['Nov 3, 9:00-12:00 ₱500'],
    'month and day without a year' => ['10/31 9:00-12:00 ₱500'],
    'purok before a time range' => ['Purok 2 9:00-11:00 ₱300'],
    'time range in pesos' => ['Oct 31 9:00-17:00 500 pesos'],
    'month name, day and year' => ['Oct 9, 2026 10:00-12:00 ₱500'],
    'purok 9 and a comma' => ['Purok 9, 10:00-12:00 ₱500'],
    'half-hour range and a thousand' => ['Oct 31 9:30-11:30 ₱1,000'],
]);

it('keeps a line of dates, times and a price (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe($text);
})->with('round 4 kept');

it('hides the whole time a mobile number cuts into', function () {
    expect((new ContactMasker)->mask('1:00 9:17 12:34 5:67'))->toBe('[number hidden]');
});

dataset('round 4 several prices', [
    'a sum of prices' => ['₱950 + ₱1,200 = ₱2,150', '₱[number hidden]'],
    'P prices' => ['P950 P1200 P3450', 'P[number hidden]'],
    'peso prices' => ['₱950 ₱1,200 ₱3,450', '₱[number hidden]'],
]);

it('hides a mobile-shaped run of more than one price, an accepted false positive (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 4 several prices');

dataset('round 4 emails before a slash', [
    'a bare slash' => ['juandc88 at gmail.com/', '[email hidden]/'],
    'the slash word' => ['juandc88 at gmail dot com slash', '[email hidden] slash'],
    'a spaced slash' => ['juandc88 (at) yahoo.com / ok', '[email hidden] / ok'],
    'a slash and a word' => ['email: juandc88 at gmail.com/ salamat', 'email: [email hidden]/ salamat'],
]);

it('hides the whole spelled email when a slash without a path follows (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 4 emails before a slash');

dataset('round 4 handles after a handle word', [
    'username and a colon' => ['IG username: juandc88', 'IG username: [contact hidden]'],
    'handle and a colon' => ['IG handle: juandc88', 'IG handle: [contact hidden]'],
    'user' => ['IG user juandc88', 'IG user [contact hidden]'],
    'handle' => ['ig handle juandc88', 'ig handle [contact hidden]'],
    'profile' => ['fb profile juandc88', 'fb profile [contact hidden]'],
    'username' => ['ig username juandc88', 'ig username [contact hidden]'],
]);

it('hides a handle after username, user, handle, id, acc or profile (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 4 handles after a handle word');

it('keeps a handle word that no handle follows', function () {
    expect((new ContactMasker)->mask('Check my fb profile'))->toBe('Check my fb profile')
        ->and((new ContactMasker)->mask('ig handle nako'))->toBe('ig handle nako');
});

dataset('round 4 links', [
    'linktree' => ['linktr.ee/juandc88', '[link hidden]'],
    'spaced linktree' => ['linktr . ee / juandc88', '[link hidden]'],
    'shop domain' => ['juandc.shop', '[link hidden]'],
    'online domain' => ['juandc.online', '[link hidden]'],
    'store domain with a path' => ['juandc.store/x', '[link hidden]'],
    'fb com and a slash' => ['fb com/juandc88', '[link hidden]'],
    'fb com and the slash word' => ['fb com slash juandc88', '[link hidden]'],
    'spaced slash' => ['fb.com / juandc88', '[link hidden]'],
    'space after the slash' => ['facebook.com/ juandc88', '[link hidden]'],
    'sa before a spaced slash' => ['Message me sa fb.com / juandc88', 'Message me sa [link hidden]'],
]);

it('hides a round 4 link (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('round 4 links');

dataset('round 4 emails without a TLD', [
    'spaced at sign' => ['juandc88 @ gmail'],
    'space after the at sign' => ['juandc88@ gmail'],
    'spaced at sign and com' => ['juandc88 @ gmail com'],
    'at and com' => ['juandc88 at gmail com'],
]);

it('hides an email with a spaced or spelled at sign and a provider but no TLD (:dataset)', function (string $text) {
    expect((new ContactMasker)->mask($text))->toBe('[email hidden]');
})->with('round 4 emails without a TLD');

it('keeps a provider named after at or sa without a TLD', function () {
    expect((new ContactMasker)->mask('Naa sa gmail nako'))->toBe('Naa sa gmail nako')
        ->and((new ContactMasker)->mask('Meet at 3pm'))->toBe('Meet at 3pm')
        ->and((new ContactMasker)->mask('Kita ta @ 3pm'))->toBe('Kita ta @ 3pm');
});

it('hides the whole text when the email, link or handle pass cannot run its patterns', function () {
    $jit = (string) ini_get('pcre.jit');
    $limit = (string) ini_get('pcre.backtrack_limit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '5');

    try {
        $email = (new ContactMasker)->mask('email juandc88@gmail.com ok');
        $handle = (new ContactMasker)->mask('ig juandc88');
        $across = (new ContactMasker)->maskAcross(['hello'], 'ig juandc88');
    } finally {
        ini_set('pcre.jit', $jit);
        ini_set('pcre.backtrack_limit', $limit);
    }

    expect($email)->toBe('[number hidden]')
        ->and($handle)->toBe('[number hidden]')
        ->and($across)->toBe('[number hidden]');
});

dataset('chains of yearless dates', [
    'comma gaps' => ['09/17, 12/3, 4/5, 6/7', '[number hidden]'],
    'no leading 0' => ['9/17, 12/3, 4/5, 6/7', '[number hidden]'],
    'in a sentence' => ['Free ako 09/17, 12/3, 4/5, 6/7 ok?', 'Free ako [number hidden] ok?'],
    'other dates' => ['09/27, 10/8, 5/3, 1/2', '[number hidden]'],
    'plus gaps' => ['09/17 + 12/3 + 4/5 + 6/7', '[number hidden]'],
    'a time among them' => ['09/17 12:30, 4/5, 6/7', '[number hidden]'],
    'a label first' => ['09, 17/1 2/3 4/5 6/7', '[number hidden]'],
]);

it('hides a mobile number laid out as more than one yearless date (:dataset)', function (string $text, string $masked) {
    expect((new ContactMasker)->mask($text))->toBe($masked);
})->with('chains of yearless dates');

it('hides the end of a chain of yearless dates begun in an earlier message', function () {
    expect((new ContactMasker)->maskAcross(['09/17, 12/3'], '4/5, 6/7'))->toBe('[number hidden]');
});
