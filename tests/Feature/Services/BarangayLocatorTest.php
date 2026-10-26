<?php

use App\Exceptions\Domain\OutsideServiceArea;
use App\Models\Barangay;
use App\Services\BarangayLocator;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\Support\TaskFixtures as T;

beforeEach(fn () => T::boot());

function locator(): BarangayLocator
{
    return app(BarangayLocator::class);
}

function pointAt(float $km, int $bearing = 90): Point
{
    [$lat, $lng] = T::destination(T::SEARCH_LAT, T::SEARCH_LNG, $km * 1000, $bearing);

    return new Point($lat, $lng, 4326);
}

function barangayAt(string $key, float $km, int $bearing = 90, array $attributes = []): Barangay
{
    return Barangay::factory()->create(['key' => $key, 'center' => pointAt($km, $bearing)] + $attributes);
}

it('picks the nearest active barangay and reports the distance in metres', function () {
    $near = barangayAt('near', 0.5);
    barangayAt('far', 1.5);

    $found = locator()->nearestActive(pointAt(0.45));

    expect($found['barangay']->id)->toBe($near->id)
        ->and($found['distance_m'])->toEqualWithDelta(50, 3);
});

it('skips an inactive barangay even when it is closer', function () {
    barangayAt('closer-but-off', 0.1, 90, ['active' => false]);

    $found = locator()->nearestActive(pointAt(0.1));

    expect($found['barangay']->key)->toBe('daro');
});

it('returns null when there is no active barangay', function () {
    Barangay::query()->update(['active' => false]);

    expect(locator()->nearestActive(pointAt(0.1)))->toBeNull();
});

it('resolves a pin inside the nearest barangay radius', function () {
    expect(locator()->resolve(pointAt(0.7), null)->key)->toBe('daro');
});

it('refuses a pin farther than radius_m from every active center', function () {
    expect(fn () => locator()->resolve(pointAt(0.85), null))->toThrow(OutsideServiceArea::class);
});

it('refuses a pin whose only nearby barangay is inactive', function () {
    Barangay::query()->update(['active' => false]);

    expect(fn () => locator()->resolve(pointAt(0.1), null))->toThrow(OutsideServiceArea::class);
});

it('honours an override that is not the nearest when the pin is within its radius', function () {
    $other = barangayAt('boundary', 1.0, 90, ['radius_m' => 800]);
    $pin = pointAt(0.45);

    expect(locator()->nearestActive($pin)['barangay']->key)->toBe('daro')
        ->and(locator()->resolve($pin, 'boundary')->id)->toBe($other->id);
});

it('ignores an override whose radius does not reach the pin and uses the nearest instead', function () {
    barangayAt('too-far', 3.0, 90);

    expect(locator()->resolve(pointAt(0.2), 'too-far')->key)->toBe('daro');
});

it('ignores an inactive override and uses the nearest instead', function () {
    barangayAt('off', 0.3, 90, ['active' => false]);

    expect(locator()->resolve(pointAt(0.3), 'off')->key)->toBe('daro');
});

it('ignores an unknown override key', function () {
    expect(locator()->resolve(pointAt(0.3), 'no-such-barangay')->key)->toBe('daro');
});

it('reads latitude and longitude in the right order in MySQL (axis-order proof)', function () {
    // Two fixed Dumaguete points, written through the spatial package: Rizal Boulevard and Silliman gate.
    $a = new Point(9.3068, 123.3054, 4326);
    $b = new Point(9.3068, 123.3167, 4326);
    $barangay = Barangay::factory()->create(['key' => 'axis-a', 'center' => $a]);
    $other = Barangay::factory()->create(['key' => 'axis-b', 'center' => $b]);

    $row = DB::selectOne(
        'SELECT ST_Distance_Sphere(a.center, b.center) AS d FROM barangays a, barangays b WHERE a.id = ? AND b.id = ?',
        [$barangay->id, $other->id],
    );

    $expected = T::haversine(9.3068, 123.3054, 9.3068, 123.3167);
    expect($expected)->toEqualWithDelta(1240, 20)
        ->and((float) $row->d)->toEqualWithDelta($expected, $expected * 0.005);
});
