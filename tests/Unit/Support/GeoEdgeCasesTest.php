<?php

use App\Support\Geo;
use MatanYadaev\EloquentSpatial\Objects\Point;

it('rounds fractional metres once, not twice', function (float $meters, float $km) {
    expect(Geo::km($meters))->toBe($km);
})->with([
    '1249.6 m is 1.2 km' => [1249.6, 1.2],
    '1249.4 m is 1.2 km' => [1249.4, 1.2],
    '1250.0 m is 1.3 km' => [1250.0, 1.3],
    '49.9 m is 0.0 km' => [49.9, 0.0],
]);

it('refuses an offset range whose minimum is above its maximum', function () {
    Geo::approximate(new Point(9.3, 123.3, 4326), 300, 100);
})->throws(InvalidArgumentException::class);
