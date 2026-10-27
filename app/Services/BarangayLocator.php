<?php

namespace App\Services;

use App\Exceptions\Domain\OutsideServiceArea;
use App\Models\Barangay;
use App\Support\Geo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Maps a pin to a barangay by distance to the active barangay centers
 * (no geocoding API). The service area is the union of the active circles.
 */
class BarangayLocator
{
    /** About 55 km around the outermost barangay centers. */
    public const SERVICE_AREA_MARGIN_DEG = 0.5;

    public const AREA_VERSION_KEY = 'barangays.service_area.version';

    /**
     * @return array{barangay: Barangay, distance_m: float}|null
     */
    public function nearestActive(Point $pin): ?array
    {
        $barangay = $this->withDistance($pin)->orderBy('distance_m')->orderBy('id')->first();

        return $barangay === null ? null : ['barangay' => $barangay, 'distance_m' => (float) $barangay->getAttribute('distance_m')];
    }

    /**
     * The barangay a task at $pin belongs to. An override key wins only when that
     * barangay is active and reaches the pin (decision 0004 #3).
     *
     * @throws OutsideServiceArea
     */
    public function resolve(Point $pin, ?string $key): Barangay
    {
        return $this->override($pin, $key) ?? $this->nearestOrFail($pin);
    }

    /**
     * The nearest active barangay whose radius reaches the pin.
     *
     * @throws OutsideServiceArea
     */
    public function nearestOrFail(Point $pin): Barangay
    {
        $nearest = $this->nearestActive($pin);

        if ($nearest === null || $nearest['distance_m'] > $nearest['barangay']->radius_m) {
            throw new OutsideServiceArea;
        }

        return $nearest['barangay'];
    }

    /**
     * Whether the barangay is active and its radius reaches the pin.
     */
    public function contains(Barangay $barangay, Point $pin): bool
    {
        return $barangay->active && Geo::distance($barangay->center, $pin) <= $barangay->radius_m;
    }

    /**
     * The barangay named by $key when it is active and its radius reaches the pin; otherwise null.
     */
    public function override(Point $pin, ?string $key): ?Barangay
    {
        if ($key === null) {
            return null;
        }

        $barangay = $this->withDistance($pin)->where('key', $key)->first();

        return $barangay !== null && (float) $barangay->getAttribute('distance_m') <= $barangay->radius_m ? $barangay : null;
    }

    /**
     * The box around every active barangay center plus SERVICE_AREA_MARGIN_DEG,
     * or null when no barangay is active. Feed and distance locations must fall inside it.
     *
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}|null
     */
    public function serviceAreaBox(): ?array
    {
        $version = Cache::get(self::AREA_VERSION_KEY);

        if (! is_string($version)) {
            self::flushServiceArea();
            $version = (string) Cache::get(self::AREA_VERSION_KEY);
        }

        // Cached as a one-element list so a cached null (no active barangay) is told apart from a miss.
        return Cache::remember("barangays.service_area.{$version}", 3600, fn () => [$this->computeServiceAreaBox()])[0];
    }

    /**
     * A new cache version; a reader that computed the old box stores it under the old key.
     */
    public static function flushServiceArea(): void
    {
        Cache::forever(self::AREA_VERSION_KEY, (string) Str::ulid());
    }

    /**
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}|null
     */
    private function computeServiceAreaBox(): ?array
    {
        $row = Barangay::query()->where('active', true)
            ->selectRaw('MIN(ST_Latitude(center)) AS min_lat, MAX(ST_Latitude(center)) AS max_lat, MIN(ST_Longitude(center)) AS min_lng, MAX(ST_Longitude(center)) AS max_lng')
            ->toBase()
            ->first();

        if ($row === null || $row->min_lat === null) {
            return null;
        }

        return [
            'min_lat' => (float) $row->min_lat - self::SERVICE_AREA_MARGIN_DEG,
            'max_lat' => (float) $row->max_lat + self::SERVICE_AREA_MARGIN_DEG,
            'min_lng' => (float) $row->min_lng - self::SERVICE_AREA_MARGIN_DEG,
            'max_lng' => (float) $row->max_lng + self::SERVICE_AREA_MARGIN_DEG,
        ];
    }

    /**
     * @return Builder<Barangay>
     */
    private function withDistance(Point $pin): Builder
    {
        return Barangay::query()
            ->select('barangays.*')
            ->selectRaw("ST_Distance_Sphere(center, ST_GeomFromText(?, 4326, 'axis-order=long-lat'), ?) AS distance_m", [$pin->toWkt(), Geo::EARTH_RADIUS_M])
            ->where('active', true);
    }
}
