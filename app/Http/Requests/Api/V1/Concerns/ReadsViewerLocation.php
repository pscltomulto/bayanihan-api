<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Services\BarangayLocator;
use Closure;
use Illuminate\Validation\Validator;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * The optional viewer location (lat, lng) of a read request: used for that
 * request only, never stored, and refused outside the service area so no
 * query is built around the poles or the antimeridian.
 */
trait ReadsViewerLocation
{
    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['lat', 'lng']) || ! is_numeric($this->input('lat')) || ! is_numeric($this->input('lng'))) {
                return;
            }

            $box = app(BarangayLocator::class)->serviceAreaBox();
            $lat = (float) $this->input('lat');
            $lng = (float) $this->input('lng');

            if ($box === null || $lat < $box['min_lat'] || $lat > $box['max_lat'] || $lng < $box['min_lng'] || $lng > $box['max_lng']) {
                $validator->errors()->add('lat', 'That location is outside the area we serve.');
            }
        }];
    }

    public function origin(): ?Point
    {
        $lat = $this->validated('lat');
        $lng = $this->validated('lng');

        return $lat === null || $lng === null ? null : new Point((float) $lat, (float) $lng, 4326);
    }
}
