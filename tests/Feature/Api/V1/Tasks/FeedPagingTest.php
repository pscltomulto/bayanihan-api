<?php

use App\Models\User;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::bootApi('tasks.index'));

/**
 * Walk every page and return the list of pages, each a list of ulids.
 *
 * @param  array<string, mixed>  $query
 * @return list<list<string>>
 */
function walk(User $viewer, array $query): array
{
    $pages = [];
    $cursor = null;

    do {
        $response = T::get($viewer, '/api/v1/tasks', $query + ($cursor === null ? [] : ['cursor' => $cursor]))->assertOk();
        $pages[] = array_column($response->json('data'), 'ulid');
        $cursor = $response->json('meta.next_cursor');
    } while ($cursor !== null && count($pages) < 10);

    return $pages;
}

it('pages 45 tasks nearest-first as 20, 20 and 5 with no duplicates or gaps', function () {
    $poster = T::viewer();
    $expected = [];
    foreach (range(0, 44) as $i) {
        $expected[] = T::taskAt(0.2 + $i * 0.1, 0, [], $poster)->ulid;
    }

    $pages = walk(T::viewer(), ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'radius_km' => 5, 'sort' => 'nearest']);

    expect(array_map('count', $pages))->toBe([20, 20, 5])
        ->and(array_merge(...$pages))->toBe($expected);
});

it('pages 45 tasks newest-first as 20, 20 and 5 with no duplicates or gaps', function () {
    $poster = T::viewer();
    $expected = [];
    foreach (range(0, 44) as $i) {
        $expected[] = T::taskAt(0.5, 0, ['created_at' => now()->subMinutes($i + 1)], $poster)->ulid;
    }

    $pages = walk(T::viewer(), ['sort' => 'newest']);

    expect(array_map('count', $pages))->toBe([20, 20, 5])
        ->and(array_merge(...$pages))->toBe($expected);
});

it('never repeats or drops tasks at the same distance across a page boundary', function () {
    $poster = T::viewer();
    $a = T::taskAt(1.0, 0, [], $poster);
    $b = T::taskAt(1.0, 0, ['approx_location' => $a->approx_location], $poster);
    $c = T::taskAt(2.0, 0, [], $poster);
    $d = T::taskAt(1.0, 0, ['approx_location' => $a->approx_location], $poster);

    $pages = walk(T::viewer(), ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'sort' => 'nearest', 'per_page' => 1]);

    $all = array_merge(...$pages);
    expect($pages)->toHaveCount(4)
        ->and($all)->toHaveCount(4)
        ->and(array_slice($all, 0, 3))->toEqualCanonicalizing([$a->ulid, $b->ulid, $d->ulid])
        ->and($all[3])->toBe($c->ulid);
});

it('never repeats or drops tasks created at the same instant across a page boundary', function () {
    $poster = T::viewer();
    $at = now()->subHour();
    $ulids = collect(range(1, 5))->map(fn () => T::taskAt(0.5, 0, ['created_at' => $at], $poster)->ulid)->all();

    $pages = walk(T::viewer(), ['sort' => 'newest', 'per_page' => 2]);

    expect(array_map('count', $pages))->toBe([2, 2, 1])
        ->and(array_merge(...$pages))->toEqualCanonicalizing($ulids)
        ->and(array_unique(array_merge(...$pages)))->toHaveCount(5);
});

it('ends with a null next_cursor on the last page', function () {
    $poster = T::viewer();
    T::taskAt(0.5, 0, [], $poster);
    T::taskAt(0.6, 0, [], $poster);

    $first = T::get(T::viewer(), '/api/v1/tasks', ['per_page' => 2])->assertOk();

    expect($first->json('data'))->toHaveCount(2)
        ->and($first->json('meta.next_cursor'))->toBeNull();
});

it('keeps paging stable when a nearer task appears between pages', function () {
    $poster = T::viewer();
    $tasks = collect(range(1, 4))->map(fn (int $i) => T::taskAt(0.5 * $i, 0, [], $poster)->ulid)->all();
    $query = ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG, 'sort' => 'nearest', 'per_page' => 2];

    $first = T::get(T::viewer(), '/api/v1/tasks', $query)->assertOk();
    T::taskAt(0.1, 0, [], $poster);
    $second = T::get(T::viewer(), '/api/v1/tasks', $query + ['cursor' => $first->json('meta.next_cursor')])->assertOk();

    expect(array_column($first->json('data'), 'ulid'))->toBe([$tasks[0], $tasks[1]])
        ->and(array_column($second->json('data'), 'ulid'))->toBe([$tasks[2], $tasks[3]]);
});
