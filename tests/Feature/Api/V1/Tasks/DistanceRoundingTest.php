<?php

use Tests\Support\TaskFixtures as T;

/*
| distance_km rounds the exact distance once: 1249.6 m is 1.2 km. Rounding to
| whole metres first (1250 m) would give 1.3 km.
*/

beforeEach(fn () => T::bootApi('tasks.index', 'tasks.show'));

it('reports 1249.6 m as 1.2 km in the feed', function () {
    $task = T::taskAt(1.2496, 45);

    $card = collect(T::get(T::viewer(), '/api/v1/tasks', ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG])->assertOk()->json('data'))
        ->firstWhere('ulid', $task->ulid);

    expect($card['distance_km'])->toBe(1.2);
});

it('reports 1249.6 m as 1.2 km on the task page', function () {
    $task = T::taskAt(1.2496, 45);

    $data = T::get(T::viewer(), "/api/v1/tasks/{$task->ulid}", ['lat' => T::SEARCH_LAT, 'lng' => T::SEARCH_LNG])->assertOk()->json('data');

    expect($data['distance_km'])->toBe(1.2);
});
