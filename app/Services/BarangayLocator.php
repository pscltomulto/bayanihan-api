<?php

namespace App\Services;

use App\Exceptions\Domain\OutsideServiceArea;
use App\Models\Barangay;
use Illuminate\Database\Eloquent\Builder;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Maps a pin to a barangay by distance to the active barangay centers
 * (no geocoding API). The service area is the union of the active circles.
 */
class BarangayLocator
{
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
        if (($override = $this->override($pin, $key)) !== null) {
            return $override;
        }

        $nearest = $this->nearestActive($pin);

        if ($nearest === null || $nearest['distance_m'] > $nearest['barangay']->radius_m) {
            throw new OutsideServiceArea;
        }

        return $nearest['barangay'];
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
     * @return Builder<Barangay>
     */
    private function withDistance(Point $pin): Builder
    {
        return Barangay::query()
            ->select('barangays.*')
            ->selectRaw("ST_Distance_Sphere(center, ST_GeomFromText(?, 4326, 'axis-order=long-lat')) AS distance_m", [$pin->toWkt()])
            ->where('active', true);
    }
}
