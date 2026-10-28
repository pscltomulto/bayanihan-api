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
