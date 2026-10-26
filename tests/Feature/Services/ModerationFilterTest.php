<?php

use App\Enums\ModerationAction;
use App\Enums\ModerationLanguage;
use App\Models\ModerationWord;
use App\Services\ModerationFilter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::flushModerationCache());

function word(string $word, ModerationAction $action, ModerationLanguage $language = ModerationLanguage::En): ModerationWord
{
    return ModerationWord::factory()->create(['word' => $word, 'action' => $action, 'language' => $language]);
}

/**
 * @param  array<string, string|null>  $fields
 * @return array{0: string, 1: list<string>}
 */
function check(array $fields): array
{
    $result = app(ModerationFilter::class)->check($fields);
    $action = is_object($result->action) && isset($result->action->value) ? $result->action->value : $result->action;

    return [(string) $action, $result->fields];
}

it('blocks a block word in the description and names only that field', function () {
    word('forbidden', ModerationAction::Block);

    expect(check(['title' => 'Wash my car', 'description' => 'This is a forbidden job for anyone']))
        ->toBe(['block', ['description']]);
});

it('marks a review word in the title as review', function () {
    word('suspect', ModerationAction::Review);

    expect(check(['title' => 'A suspect task', 'description' => 'Plain and clean description here']))
        ->toBe(['review', ['title']]);
});

it('lets block win when a block word and a review word are both present', function () {
    word('forbidden', ModerationAction::Block);
    word('suspect', ModerationAction::Review);

    [$action] = check(['title' => 'suspect title', 'description' => 'and a forbidden description']);

    expect($action)->toBe('block');
});

it('returns clean with no fields when nothing matches', function () {
    word('forbidden', ModerationAction::Block);

    expect(check(['title' => 'Laba ng damit', 'description' => 'Two baskets of laundry, please']))->toBe(['clean', []]);
});

it('ignores null fields', function () {
    word('forbidden', ModerationAction::Block);

    expect(check(['title' => 'Laba ng damit', 'landmark' => null]))->toBe(['clean', []]);
});

it('matches case-insensitively', function () {
    word('forbidden', ModerationAction::Block);

    expect(check(['title' => 'FoRbIdDeN stuff']))->toBe(['block', ['title']]);
});

it('matches a word next to punctuation', function (string $text) {
    word('forbidden', ModerationAction::Block);

    expect(check(['description' => $text]))->toBe(['block', ['description']]);
})->with([
    'comma' => 'Something, forbidden, here',
    'period' => 'Nothing but forbidden.',
    'hyphen' => 'so-forbidden-so',
    'parentheses' => 'Okay (forbidden) okay',
    'exclamation' => 'forbidden!!!',
]);

it('matches a multi-word phrase however it is spaced or punctuated', function (string $text) {
    word('wire transfer', ModerationAction::Block);

    expect(check(['description' => $text]))->toBe(['block', ['description']]);
})->with([
    'plain' => 'Please do a wire transfer for me',
    'double space' => 'Please do a wire  transfer for me',
    'upper case' => 'WIRE TRANSFER now',
]);

it('does not match a banned word inside a longer word', function (string $text) {
    word('ass', ModerationAction::Block);

    expect(check(['description' => $text]))->toBe(['clean', []]);
})->with([
    'class' => 'Tutor for a Grade 5 class on Saturday',
    'passport' => 'Bring your passport photocopy to the office',
    'assist' => 'I need someone to assist me today please',
]);

it('does not match one half of a banned phrase', function () {
    word('wire transfer', ModerationAction::Block);

    expect(check(['description' => 'Wire the lamp, then transfer the boxes']))->toBe(['clean', []]);
});

it('applies words of every list whatever the language of the poster', function (ModerationLanguage $language) {
    word('listword', ModerationAction::Block, $language);

    expect(check(['title' => 'a listword here']))->toBe(['block', ['title']]);
})->with(ModerationLanguage::cases());

it('reports every field that matched, in the order given', function () {
    word('forbidden', ModerationAction::Block);

    expect(check(['title' => 'forbidden', 'description' => 'fine fine fine fine', 'landmark' => 'forbidden gate', 'address_text' => 'forbidden road']))
        ->toBe(['block', ['title', 'landmark', 'address_text']]);
});

it('takes a word added through the model into effect on the next check', function () {
    expect(check(['title' => 'newlybanned']))->toBe(['clean', []]);

    word('newlybanned', ModerationAction::Block);

    expect(check(['title' => 'newlybanned']))->toBe(['block', ['title']]);
});

it('stops matching a word once it is deleted', function () {
    $banned = word('shortlived', ModerationAction::Block);
    expect(check(['title' => 'shortlived']))->toBe(['block', ['title']]);

    $banned->delete();

    expect(check(['title' => 'shortlived']))->toBe(['clean', []]);
});

it('applies an action change on the next check', function () {
    $banned = word('flipword', ModerationAction::Review);
    expect(check(['title' => 'flipword']))->toBe(['review', ['title']]);

    $banned->update(['action' => ModerationAction::Block]);

    expect(check(['title' => 'flipword']))->toBe(['block', ['title']]);
});

it('does not keep a word list that a slow reader loaded before a word was added (cache race)', function () {
    $raced = false;
    DB::listen(function (QueryExecuted $query) use (&$raced) {
        if (! $raced && str_contains($query->sql, 'from `moderation_words`') && str_starts_with(strtolower($query->sql), 'select')) {
            $raced = true;
            // A word is added and the cache flushed after this reader read the old list but before it stored it.
            word('racedword', ModerationAction::Block);
        }
    });

    expect(check(['title' => 'racedword']))->toBe(['clean', []])
        ->and($raced)->toBeTrue()
        ->and(check(['title' => 'racedword']))->toBe(['block', ['title']]);
});
