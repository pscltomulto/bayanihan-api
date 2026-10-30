<?php

use App\Enums\TaskStatus;
use App\Models\User;
use App\Queries\PageCursor;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

/*
| One cursor scheme for the feed (both sorts), /me/tasks and /me/jobs. A cursor
| that was altered, made up, issued for another list or sort, or issued to
| another user is a 422 on cursor, never a 500. Cursors carry no numeric ids.
*/

beforeEach(fn () => T::bootApi('tasks.index', 'me.tasks.index', 'me.jobs.index'));

/**
 * @return array{viewer: User, lists: array<string, array{0: string, 1: array<string, mixed>}>}
 */
function cursorWorld(): array
{
    $viewer = T::viewer();
    $poster = T::viewer();
    foreach (range(1, 3) as $i) {
        T::taskAt(0.3 * $i, 0, ['created_at' => now()->subMinutes($i)], $poster);
        T::task($viewer, ['created_at' => now()->subMinutes($i)]);
        T::task($poster, ['status' => TaskStatus::Assigned, 'worker_id' => $viewer->id, 'created_at' => now()->subMinutes($i)]);
    }

    return ['viewer' => $viewer, 'lists' => [
        'feed nearest' => ['/api/v1/tasks', ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'sort' => 'nearest', 'per_page' => 1]],
        'feed newest' => ['/api/v1/tasks', ['sort' => 'newest', 'per_page' => 1]],
        'my tasks' => ['/api/v1/me/tasks', ['per_page' => 1]],
        'my jobs' => ['/api/v1/me/jobs', ['per_page' => 1]],
    ]];
}

function firstCursor(User $viewer, string $uri, array $query): string
{
    $cursor = T::get($viewer, $uri, $query)->assertOk()->json('meta.next_cursor');
    expect($cursor)->toBeString();

    return $cursor;
}

it('refuses a made-up or altered cursor with 422 on cursor on every list (:dataset)', function (string $list) {
    $world = cursorWorld();
    [$uri, $query] = $world['lists'][$list];
    $cursor = firstCursor($world['viewer'], $uri, $query);
    $flipped = substr($cursor, 0, 5).($cursor[5] === 'A' ? 'B' : 'A').substr($cursor, 6);

    foreach (['garbage' => 'not-a-cursor', 'empty json' => rtrim(base64_encode('{}'), '='), 'flipped character' => $flipped, 'cut short' => substr($cursor, 0, -4), 'laravel style' => base64_encode(json_encode(['tasks.id' => 1, '_pointsToNextItems' => true]))] as $name => $bad) {
        $response = T::get($world['viewer'], $uri, $query + ['cursor' => $bad]);

        expect($response->getStatusCode())->toBe(422, "{$list}: {$name}");
        AuthFixtures::assertValidationError($response, 'cursor');
    }
})->with(['feed nearest', 'feed newest', 'my tasks', 'my jobs']);

it('refuses a cursor issued for another list or sort (:dataset)', function (string $from, string $to) {
    $world = cursorWorld();
    $cursor = firstCursor($world['viewer'], ...$world['lists'][$from]);
    [$uri, $query] = $world['lists'][$to];

    AuthFixtures::assertValidationError(T::get($world['viewer'], $uri, $query + ['cursor' => $cursor]), 'cursor');
})->with([
    'nearest into newest' => ['feed nearest', 'feed newest'],
    'newest into nearest' => ['feed newest', 'feed nearest'],
    'my tasks into my jobs' => ['my tasks', 'my jobs'],
    'my jobs into my tasks' => ['my jobs', 'my tasks'],
    'feed into my tasks' => ['feed newest', 'my tasks'],
]);

it('refuses a cursor of my own lists issued to another user (:dataset)', function (string $list) {
    $world = cursorWorld();
    [$uri, $query] = $world['lists'][$list];
    $cursor = firstCursor($world['viewer'], $uri, $query);

    AuthFixtures::assertValidationError(T::get(T::viewer(), $uri, $query + ['cursor' => $cursor]), 'cursor');
})->with(['my tasks', 'my jobs']);

it('puts no numeric id in a cursor, and the cursor is opaque to the client (:dataset)', function (string $list) {
    $world = cursorWorld();
    [$uri, $query] = $world['lists'][$list];
    $response = T::get($world['viewer'], $uri, $query)->assertOk();
    $cursor = $response->json('meta.next_cursor');
    $payload = T::openCursor($cursor);

    expect($payload)->toContain($response->json('data.0.ulid'))
        ->and($payload)->not->toContain('"id"')
        ->and($payload)->not->toContain('tasks.id')
        ->and((string) base64_decode($cursor))->not->toContain($response->json('data.0.ulid'));
})->with(['feed nearest', 'feed newest', 'my tasks', 'my jobs']);

it('keeps every cursor within the 512 characters the lists accept (:dataset)', function (string $list) {
    $world = cursorWorld();
    [$uri, $query] = $world['lists'][$list];

    expect(strlen(firstCursor($world['viewer'], $uri, $query)))->toBeLessThanOrEqual(512);
})->with(['feed nearest', 'feed newest', 'my tasks', 'my jobs']);

it('issues URL-safe cursors with no +, / or = (:dataset)', function (string $list) {
    $world = cursorWorld();

    expect(firstCursor($world['viewer'], ...$world['lists'][$list]))->toMatch('/^[A-Za-z0-9_-]+$/');
})->with(['feed nearest', 'feed newest', 'my tasks', 'my jobs']);

it('refuses a cursor in the old standard base64 form with 422 on cursor (:dataset)', function (string $list) {
    $world = cursorWorld();
    [$uri, $query] = $world['lists'][$list];
    $json = (string) base64_decode(strtr(Crypt::encryptString(T::openCursor(firstCursor($world['viewer'], $uri, $query))), '-_', '+/'));
    $old = base64_encode($json);
    for ($padding = 1; ! str_contains($old, '='); $padding++) {
        $old = base64_encode($json.str_repeat(' ', $padding));
    }
    expect(json_decode((string) base64_decode($old), true))->toHaveKey('value');

    AuthFixtures::assertValidationError(T::get($world['viewer'], $uri, $query + ['cursor' => $old]), 'cursor');
})->with(['feed nearest', 'feed newest', 'my tasks', 'my jobs']);

it('refuses a cursor with a trailing newline', function () {
    $cursor = PageCursor::encode('feed.newest', null, ['2', '2026-10-28 00:00:00', 'ulid']);

    expect(PageCursor::decode($cursor, 'feed.newest', null, 3))->toBe(['2', '2026-10-28 00:00:00', 'ulid'])
        ->and(fn () => PageCursor::decode($cursor."\n", 'feed.newest', null, 3))->toThrow(ValidationException::class);
});
