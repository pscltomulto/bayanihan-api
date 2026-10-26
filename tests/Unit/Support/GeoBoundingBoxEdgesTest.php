<?php

use App\Support\Geo;

it('keeps the box inside valid latitude and longitude ranges (:dataset)', function (float $lat, float $lng) {
    $box = Geo::boundingBox($lat, $lng, 10000);

    expect($box['min_lat'])->toBeGreaterThanOrEqual(-90.0)
        ->and($box['max_lat'])->toBeLessThanOrEqual(90.0)
        ->and($box['min_lng'])->toBeGreaterThanOrEqual(-180.0)
        ->and($box['max_lng'])->toBeLessThanOrEqual(180.0)
        ->and(is_nan($box['min_lng']) || is_nan($box['max_lng']))->toBeFalse();
})->with([
    'north pole' => [90.0, 0.0],
    'near the north pole' => [89.99, 10.0],
    'south pole' => [-90.0, 0.0],
    'antimeridian east' => [9.3, 179.99],
    'antimeridian west' => [9.3, -179.99],
]);

it('spans every longitude when the circle reaches a pole', function () {
    $box = Geo::boundingBox(89.95, 10.0, 10000);

    expect($box['min_lng'])->toBe(-180.0)->and($box['max_lng'])->toBe(180.0)->and($box['max_lat'])->toBe(90.0);
});
