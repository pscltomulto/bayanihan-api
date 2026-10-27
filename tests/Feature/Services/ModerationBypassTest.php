<?php

use App\Enums\ModerationAction;
use App\Models\ModerationWord;
use App\Services\ModerationFilter;
use Tests\Support\TaskFixtures as T;

/*
| Security review M2 / M-B: text written to slip past the keyword filter.
| A blocked word written plainly (after lookalike, width and accent folding)
| is blocked. Found only by gluing pieces of text together, it is held for
| review instead (lead decision, fix round 3), because those forms also glue
| ordinary words. Ordinary text must stay clean.
*/

beforeEach(function () {
    T::flushModerationCache();
    ModerationWord::factory()->create(['word' => 'shabu', 'action' => ModerationAction::Block]);
    ModerationWord::factory()->create(['word' => 'ass', 'action' => ModerationAction::Block]);
});

function bypassAction(string $text): string
{
    return app(ModerationFilter::class)->check(['description' => $text])->action;
}

it('blocks a blocked word written plainly behind folding (:dataset)', function (string $text) {
    expect(bypassAction($text))->toBe('block');
})->with([
    'zero-width space inside' => ["May sha\u{200B}bu dito"],
    'zero-width joiner inside' => ["May s\u{200D}habu dito"],
    'soft hyphen inside' => ["May sha\u{00AD}bu dito"],
    'word joiner inside' => ["May shab\u{2060}u dito"],
    'Hangul filler inside' => ["May sha\u{3164}bu dito"],
    'combining grapheme joiner inside' => ["May sha\u{034F}bu dito"],
    'Mongolian variation selector inside' => ["May sha\u{180B}bu dito"],
    'variation selector inside' => ["May sha\u{FE0F}bu dito"],
    'tag character inside' => ["May sha\u{E0041}bu dito"],
    'shorthand format control inside' => ["May sha\u{1BCA0}bu dito"],
    'fullwidth letters' => ['May ｓｈａｂｕ dito'],
    'mathematical bold letters' => ["May \u{1D42C}\u{1D421}\u{1D41A}\u{1D41B}\u{1D42E} dito"],
    'circled letters' => ['May ⓢⓗⓐⓑⓤ dito'],
    'squared letters' => ['May 🅂🄷🄰🄱🅄 dito'],
    'precomposed accents' => ['May shàbú dito'],
    'combining accents' => ["May sha\u{0300}bu\u{0301} dito"],
    'dotted and hooked letters' => ['May ṣĥābū dito'],
    'Cyrillic lookalikes' => ['May ѕһаbu dito'],
    'Cyrillic hard sign as b' => ['May ѕһаъu dito'],
    'Cyrillic capitals' => ['May SНАBU dito'],
    'Greek lookalikes' => ['May shαbυ dito'],
    'Greek capital Eta' => ["May S\u{0397}ABU dito"],
    'Greek capitals' => ["May S\u{0397}\u{0391}\u{0392}U dito"],
    'Cyrillic capital Dze' => ["May \u{0405}HABU dito"],
    'small capitals' => ["May \u{A731}\u{029C}\u{1D00}\u{0299}\u{1D1C} dito"],
    'Armenian lookalikes' => ["May s\u{0570}abu dito"],
    'Armenian u' => ["May shab\u{057D} dito"],
    'Greek mu as u' => ["May shab\u{03BC} dito"],
    'Latin alpha' => ["May sh\u{0251}bu dito"],
    's with hook' => ['May ʂhabu dito'],
    'Cherokee capital S' => ['May Ꮪhabu dito'],
    'Cherokee small s' => ['May ꮪhabu dito'],
    'Cherokee small letters' => ['May ꮥꮒꭺꮟu dito'],
    'Lisu capitals' => ['May ꓢꓧꓮꓐꓴ dito'],
    'Coptic alpha' => ["May sh\u{2C81}bu dito"],
    'trailing punctuation' => ['May shabu.'],
]);

it('holds a blocked word found only by gluing pieces together for review (:dataset)', function (string $text) {
    expect(bypassAction($text))->toBe('review');
})->with([
    'letters with dots' => ['May s.h.a.b.u dito'],
    'letters with spaces' => ['May s h a b u dito'],
    'letters with dashes' => ['May s-h-a-b-u dito'],
    'letters with slashes' => ['May s/h/a/b/u dito'],
    'letters with commas' => ['May s,h,a,b,u dito'],
    'letters with mixed separators' => ['May s . h _ a / b * u dito'],
    'upper case spelled out' => ['May S.H.A.B.U dito'],
    'fullwidth spelled out' => ['May ｓ ｈ ａ ｂ ｕ dito'],
    'hyphen inside the word' => ['May sha-bu dito'],
    'dot inside the word' => ['May sha.bu dito'],
    'underscore inside the word' => ['May sha_bu dito'],
    'several separators inside the word' => ['May s-ha.b_u dito'],
    'hyphens between letter groups' => ['May sh-a-bu dito'],
    'spelled out after a single-letter word' => ['buy a s h a b u'],
    'spelled out after a stray letter' => ['x s-h-a-b-u'],
    'last letter split off' => ['May shab u dito'],
    'last letter split off by two spaces' => ['May shab  u dito'],
    'first letter split off' => ['May s habu dito'],
    'split in two words' => ['May sha bu dito'],
    'split after two letters' => ['May sh abu dito'],
    'split across a line break' => ["May sha\nbu dito"],
    'split around a lone a' => ['May sh a bu dito'],
    'spelled-out start then a word' => ['May s h a bu dito'],
    'a word then spelled-out letters' => ['May sh a b u dito'],
    'a word then a split' => ['May sh ab u dito'],
    'Latin mixed with an unmapped script' => ['May shabж dito'],
]);

it('holds a blocked phrase found only by gluing pieces together for review (:dataset)', function (string $text) {
    ModerationWord::factory()->create(['word' => 'buy shabu', 'action' => ModerationAction::Block]);
    ModerationWord::query()->where('word', 'shabu')->delete();

    expect(bypassAction($text))->toBe('review');
})->with([
    'spelled out' => ['buy s h a b u'],
    'split in two' => ['buy sha bu'],
    'last letter split off' => ['buy shab u'],
    'hyphen inside' => ['buy  sha-bu'],
]);

it('keeps ordinary text clean when gluing could make a blocked word (:dataset)', function (string $text, string $word) {
    if (! ModerationWord::query()->where('word', $word)->exists()) {
        ModerationWord::factory()->create(['word' => $word, 'action' => ModerationAction::Block]);
    }

    expect(bypassAction($text))->toBe('clean');
})->with([
    'put a new bulb' => ['Please put a new bulb in the kitchen', 'puta'],
    'put a shelf' => ['Need someone to put a shelf up', 'puta'],
    'it is hit or miss' => ["It's hit or miss with this aircon", 'shit'],
    'it is, typographic apostrophe' => ['It’s hit or miss with this aircon', 'shit'],
    'fix a hole' => ['fix a hole', 'ahole'],
    'look for a hole' => ['Look for a hole in the roof', 'ahole'],
    'coffee or water' => ['Kape o tubig, bahala ka', 'otubig'],
    'child or elder' => ['Bantay sa bata o tigulang', 'batao'],
    'child or elder, other side' => ['Bantay sa bata o tigulang', 'otigulang'],
    'Gag o ka' => ['Gag o ka', 'gago'],
    'U.S.A.' => ['Need a hand at the U.S.A. store', 'ass'],
    'size letters' => ['Plan B, size S M L, U S A', 'ass'],
    'o ten pesos' => ['Bayad 50 o ten pesos tip', 'oten'],
    'a gago' => ['a gago', 'agago'],
    'a gate' => ['Install a gate latch', 'agate'],
    'a wall' => ['Paint a wall and fix a door', 'awall'],
    'a shit ton' => ['Help me sort a shit ton of clothes', 'ashit'],
    'a ho me' => ['Need a ho me cleaner', 'aho'],
    'a so on' => ['Deliver to Bldg a so on', 'aso'],
    'at Pinamalayan' => ['Pick up at Pinamalayan', 'tpin'],
    'lets eat' => ["It's a bus stop near Let's Eat", 'sab'],
]);

it('still does not match a blocked word inside a longer word (:dataset)', function (string $text) {
    expect(bypassAction($text))->toBe('clean');
})->with([
    'class' => 'Tutor for a Grade 5 class on Saturday',
    'passport' => 'Bring your passport photocopy to the office',
    'accented class' => 'Tutor for a Grade 5 clàss on Saturday',
    'spelled-out letters next to a longer word' => 'Plan A as backup, then sa class',
    'a single letter before a word that contains it' => 'Grade a class reunion',
    'a word with a hyphenated prefix' => 'Pick up the co-class notes',
    'single letters around a word' => 'a class b',
    'bass guitar' => 'Carry my bass guitar',
]);

it('blocks a plain whole word even when a derived form also matches', function () {
    expect(bypassAction('May shabu at s h a b u dito'))->toBe('block');
});

it('fails closed on text that is not valid UTF-8 (:dataset)', function (string $text) {
    app(ModerationFilter::class)->check(['description' => $text]);
})->throws(InvalidArgumentException::class)->with([
    'broken two-byte sequence' => ["May sha\xC3\x28bu dito"],
    'overlong slash' => ["sha\xC0\xAFbu"],
    'lone surrogate' => ["sha\xED\xA0\x80bu"],
    'above U+10FFFF' => ["sha\xF4\x90\x80\x80bu"],
]);
