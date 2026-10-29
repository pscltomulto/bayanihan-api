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
