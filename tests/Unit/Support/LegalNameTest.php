<?php

use App\Support\LegalName;

/*
| Fix round 2 (9a) G6: two legal names are the same person's when they match
| after NFC normalisation, with every run of Unicode whitespace (no-break
| spaces included) collapsed to one space, trimmed, in any case.
*/

it('treats :dataset as the same name', function (string $a, string $b) {
    expect(LegalName::same($a, $b))->toBeTrue();
})->with([
    'no-break spaces at the edges' => ["\u{00A0}Rosa Maria Dumaguete\u{00A0}", 'Rosa Maria Dumaguete'],
    'a no-break space between words' => ["Rosa\u{00A0}Maria Dumaguete", 'Rosa Maria Dumaguete'],
    'mixed whitespace runs' => ["Rosa \u{2003}\t Maria\u{202F}Dumaguete", 'rosa maria dumaguete'],
    'composed and decomposed ñ' => ["Jose Pe\u{00F1}a", "Jose Pen\u{0303}a"],
    'composed and decomposed Ñ in any case' => ["JOSE PE\u{00D1}A", "jose pen\u{0303}a"],
]);

it('keeps different names apart', function (string $a, string $b) {
    expect(LegalName::same($a, $b))->toBeFalse();
})->with([
    'n and ñ' => ['Jose Pena', "Jose Pe\u{00F1}a"],
    'joined words' => ['Rosa Maria', 'RosaMaria'],
    'two different invalid UTF-8 strings' => ["Rosa\xFF", "Juan\xFE"],
]);
