<?php

use App\Enums\ModerationAction;
use App\Models\ModerationWord;
use App\Services\ModerationFilter;
use Tests\Support\TaskFixtures as T;

/*
| Security review M2: text written to slip past the keyword filter. Each
| disguise of the blocked word "shabu" must still be caught, and the
| normalization must not create matches inside ordinary words.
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

it('catches a disguised blocked word (:dataset)', function (string $text) {
    expect(bypassAction($text))->toBe('block');
})->with([
    'zero-width space inside' => ["May sha\u{200B}bu dito"],
    'zero-width joiner inside' => ["May s\u{200D}habu dito"],
    'soft hyphen inside' => ["May sha\u{00AD}bu dito"],
    'word joiner inside' => ["May shab\u{2060}u dito"],
    'fullwidth letters' => ['May ｓｈａｂｕ dito'],
    'mathematical bold letters' => ["May \u{1D42C}\u{1D421}\u{1D41A}\u{1D41B}\u{1D42E} dito"],
    'precomposed accents' => ['May shàbú dito'],
    'combining accents' => ["May sha\u{0300}bu\u{0301} dito"],
    'Cyrillic lookalikes' => ['May ѕһаbu dito'],
    'Cyrillic capitals' => ['May SНАBU dito'],
    'Greek lookalikes' => ['May shαbυ dito'],
    'letters with dots' => ['May s.h.a.b.u dito'],
    'letters with spaces' => ['May s h a b u dito'],
    'letters with dashes' => ['May s-h-a-b-u dito'],
    'letters with mixed separators' => ['May s . h _ a / b * u dito'],
    'upper case spelled out' => ['May S.H.A.B.U dito'],
]);

it('still does not match a blocked word inside a longer word (:dataset)', function (string $text) {
    expect(bypassAction($text))->toBe('clean');
})->with([
    'class' => 'Tutor for a Grade 5 class on Saturday',
    'passport' => 'Bring your passport photocopy to the office',
    'accented class' => 'Tutor for a Grade 5 clàss on Saturday',
    'spelled-out letters next to a longer word' => 'Plan A as backup, then sa class',
]);
