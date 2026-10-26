<?php

use App\Support\Geo;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\Support\TaskFixtures;

/*
| Geo is pure math: no framework, no database. Expected distances come from an
| independent haversine in TaskFixtures.
*/

function dumaguete(): Point
{
    return new Point(TaskFixtures::SEARCH_LAT, TaskFixtures::SEARCH_LNG, 4326);
}

it('moves a point the requested distance at any bearing (:dataset)', function (int $bearing, int $meters) {
    $origin = dumaguete();

    $moved = Geo::offset($origin, $meters, $bearing);

    $distance = TaskFixtures::haversine($origin->latitude, $origin->longitude, $moved->latitude, $moved->longitude);
    expect($distance)->toEqualWithDelta($meters, 1.0);
})->with(function () {
    $cases = [];

    foreach ([0, 90, 180, 270, random_int(1, 359)] as $bearing) {
        foreach ([100, 300] as $meters) {
            $cases["bearing {$bearing} at {$meters} m"] = [$bearing, $meters];
        }
    }

    return $cases;
});

it('moves north to a higher latitude and east to a higher longitude', function () {
    $origin = dumaguete();

    expect(Geo::offset($origin, 200, 0)->latitude)->toBeGreaterThan($origin->latitude)
        ->and(Geo::offset($origin, 200, 90)->longitude)->toBeGreaterThan($origin->longitude)
        ->and(Geo::offset($origin, 200, 180)->latitude)->toBeLessThan($origin->latitude)
        ->and(Geo::offset($origin, 200, 270)->longitude)->toBeLessThan($origin->longitude);
});

it('returns a point with SRID 4326', function () {
    expect(Geo::offset(dumaguete(), 150, 45)->srid)->toBe(4326);
});

it('builds a bounding box that contains the circle\'s north, south, east and west points (:dataset)', function (int $meters) {
    $box = Geo::boundingBox(TaskFixtures::SEARCH_LAT, TaskFixtures::SEARCH_LNG, $meters);

    foreach ([0, 90, 180, 270] as $bearing) {
        [$lat, $lng] = TaskFixtures::destination(TaskFixtures::SEARCH_LAT, TaskFixtures::SEARCH_LNG, $meters, $bearing);

        expect($lat)->toBeGreaterThanOrEqual($box['min_lat'])->toBeLessThanOrEqual($box['max_lat'])
            ->and($lng)->toBeGreaterThanOrEqual($box['min_lng'])->toBeLessThanOrEqual($box['max_lng']);
    }
})->with([1000, 3000, 5000, 10000]);

it('does not make the bounding box more than a few percent larger than the circle', function () {
    $box = Geo::boundingBox(TaskFixtures::SEARCH_LAT, TaskFixtures::SEARCH_LNG, 3000);

    $height = TaskFixtures::haversine($box['min_lat'], TaskFixtures::SEARCH_LNG, $box['max_lat'], TaskFixtures::SEARCH_LNG);
    $width = TaskFixtures::haversine(TaskFixtures::SEARCH_LAT, $box['min_lng'], TaskFixtures::SEARCH_LAT, $box['max_lng']);

    expect($height)->toEqualWithDelta(6000, 6000 * 0.03)
        ->and($width)->toEqualWithDelta(6000, 6000 * 0.03);
});

it('rounds kilometres to one decimal, half away from zero', function (int $meters, float $km) {
    expect(Geo::km($meters))->toBe($km);
})->with([
    'zero' => [0, 0.0],
    '49 m' => [49, 0.0],
    '50 m' => [50, 0.1],
    '1249 m rounds down' => [1249, 1.2],
    '1250 m rounds up' => [1250, 1.3],
    '1251 m' => [1251, 1.3],
    '9999 m' => [9999, 10.0],
]);
