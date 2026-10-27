<?php

use App\Models\Barangay;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\Support\AuthFixtures;
use Tests\Support\TaskFixtures as T;

/*
| A feed or task-detail location far outside the service area (the poles, the
| antimeridian, another country) is a 422, never a 500 from an invalid box.
*/

beforeEach(fn () => T::bootApi('tasks.index', 'tasks.show'));

dataset('far locations', [
    'near the north pole' => [89.9999, 123.3],
    'near the south pole' => [-89.9999, 123.3],
    'on the antimeridian' => [9.3, 179.9999],
    'just west of the antimeridian' => [9.3, -179.9999],
    'Manila, outside the area' => [14.5995, 120.9842],
]);

it('refuses a feed location outside the service area with 422 on lat', function (float $lat, float $lng) {
    AuthFixtures::assertValidationError(T::get(T::viewer(), '/api/v1/tasks', ['lat' => $lat, 'lng' => $lng, 'radius_km' => 10]), 'lat');
})->with('far locations');

it('refuses a task-detail location outside the service area with 422 on lat', function (float $lat, float $lng) {
    $task = T::task(T::poster(0));

    AuthFixtures::assertValidationError(T::get(T::viewer(), "/api/v1/tasks/{$task->ulid}", ['lat' => $lat, 'lng' => $lng]), 'lat');
})->with('far locations');

it('accepts a location in the city and up to the margin around it', function (float $lat, float $lng) {
    T::get(T::viewer(), '/api/v1/tasks', ['lat' => $lat, 'lng' => $lng])->assertOk();
})->with([
    'the city' => [T::SEARCH_LAT, T::SEARCH_LNG],
    '40 km north' => [T::SEARCH_LAT + 0.36, T::SEARCH_LNG],
]);

it('caches the service area and widens it as soon as a barangay is added', function () {
    $queries = 0;
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'ST_Latitude(center)')) {
            $queries++;
        }
    });
    $viewer = T::viewer();
    $manila = ['lat' => 14.5995, 'lng' => 120.9842];

    AuthFixtures::assertValidationError(T::get($viewer, '/api/v1/tasks', $manila), 'lat');
    AuthFixtures::assertValidationError(T::get($viewer, '/api/v1/tasks', $manila), 'lat');
    expect($queries)->toBe(1);

    Barangay::factory()->create(['key' => 'ermita', 'center' => new Point(14.5826, 120.9787, 4326)]);

    T::get($viewer, '/api/v1/tasks', $manila)->assertOk();
});
