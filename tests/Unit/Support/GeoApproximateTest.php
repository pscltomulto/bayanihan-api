<?php

use App\Support\Geo;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\Support\TaskFixtures;

/*
| The public point must never equal the exact pin in either coordinate at the
| precision responses use (5 decimals), nor share its 4-decimal form, so a
| leak sweep for the pin strings can never match the public point.
*/

/**
 * @return list<string> the pin coordinate strings a leak sweep searches for
 */
function pinStrings(float $value): array
{
    return [number_format($value, 5, '.', ''), number_format($value, 4, '.', ''), substr(number_format($value, 5, '.', ''), 0, -1)];
}

it('keeps every drawn point inside the offset range and off both axes of the pin', function (float $lat, float $lng) {
    $pin = new Point($lat, $lng, 4326);

    foreach (range(1, 2000) as $i) {
        $point = Geo::approximate($pin, 100, 300);
        $distance = TaskFixtures::haversine($lat, $lng, $point->latitude, $point->longitude);

        expect($distance)->toBeGreaterThanOrEqual(99.0)->toBeLessThanOrEqual(301.0)
            ->and(abs($point->latitude - $lat))->toBeGreaterThanOrEqual(Geo::MIN_AXIS_GAP_DEG)
            ->and(abs($point->longitude - $lng))->toBeGreaterThanOrEqual(Geo::MIN_AXIS_GAP_DEG);

        $publicLat = (string) round($point->latitude, 5);
        $publicLng = (string) round($point->longitude, 5);
        foreach (pinStrings($lat) as $secret) {
            expect($publicLat)->not->toContain($secret);
        }
        foreach (pinStrings($lng) as $secret) {
            expect($publicLng)->not->toContain($secret);
        }
    }
})->with([
    'the fixture pin' => [TaskFixtures::PIN_LAT, TaskFixtures::PIN_LNG],
    'a pin on a rounding edge' => [9.30715, 123.30895],
]);

it('refuses an offset range too small to leave both axes', function () {
    Geo::approximate(new Point(9.3, 123.3, 4326), 1, 10);
})->throws(LogicException::class);
