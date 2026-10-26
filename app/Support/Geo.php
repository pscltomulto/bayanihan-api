<?php

namespace App\Support;

use InvalidArgumentException;
use LogicException;
use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Spherical-earth helpers for the approximate point and the feed box.
 * Pure math, no database.
 */
final class Geo
{
    public const EARTH_RADIUS_M = 6_371_008.8;

    /**
     * Least gap, in degrees on each axis, between a public point and the exact
     * pin (about 22 m), so the public coordinates never share the pin's
     * 4-decimal form (decision 0004, approximate point).
     */
    public const MIN_AXIS_GAP_DEG = 0.0002;

    /**
     * The point $meters away from $origin at compass bearing $bearingDeg (0 = north, 90 = east).
     */
    public static function offset(Point $origin, float $meters, float $bearingDeg): Point
    {
        $d = $meters / self::EARTH_RADIUS_M;
        $bearing = deg2rad($bearingDeg);
        $lat1 = deg2rad($origin->latitude);
        $lng1 = deg2rad($origin->longitude);

        $lat2 = asin(sin($lat1) * cos($d) + cos($lat1) * sin($d) * cos($bearing));
        $lng2 = $lng1 + atan2(sin($bearing) * sin($d) * cos($lat1), cos($d) - sin($lat1) * sin($lat2));

        return new Point(rad2deg($lat2), rad2deg($lng2), 4326);
    }

    /**
     * The public point for a pin: moved random_int($minMeters, $maxMeters) at a
     * random_int bearing, drawn again while either coordinate is closer than
     * MIN_AXIS_GAP_DEG to the pin's.
     */
    public static function approximate(Point $pin, int $minMeters, int $maxMeters): Point
    {
        if ($minMeters < 0 || $minMeters > $maxMeters) {
            throw new InvalidArgumentException("The approximate offset range {$minMeters}..{$maxMeters} m is not valid.");
        }

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $point = self::offset($pin, random_int($minMeters, $maxMeters), random_int(0, 359));

            if (self::keepsAxisGap($point, $pin)) {
                return $point;
            }
        }

        throw new LogicException('The approximate offset range is too small to move the point off both axes of the pin.');
    }

    /**
     * Whether both coordinates of $point are at least MIN_AXIS_GAP_DEG from the pin's.
     */
    public static function keepsAxisGap(Point $point, Point $pin): bool
    {
        return abs($point->latitude - $pin->latitude) >= self::MIN_AXIS_GAP_DEG
            && abs($point->longitude - $pin->longitude) >= self::MIN_AXIS_GAP_DEG;
    }

    /**
     * Great-circle distance in metres (haversine, same radius as the feed SQL).
     */
    public static function distance(Point $a, Point $b): float
    {
        $lat1 = deg2rad($a->latitude);
        $lat2 = deg2rad($b->latitude);
        $h = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(deg2rad($b->longitude - $a->longitude) / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($h)));
    }

    /**
     * The smallest lat/lng box that holds the circle of $meters around the point.
     *
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}
     */
    public static function boundingBox(float $lat, float $lng, float $meters): array
    {
        $d = $meters / self::EARTH_RADIUS_M;
        // A hair of slack (about 0.1 mm) so a point exactly on the circle never falls outside through float rounding.
        $dLat = rad2deg($d) + 1e-9;
        $dLng = rad2deg(asin(min(1.0, sin($d) / cos(deg2rad($lat))))) + 1e-9;

        $minLat = max(-90.0, $lat - $dLat);
        $maxLat = min(90.0, $lat + $dLat);

        // A circle that reaches a pole covers every longitude there. A box across the
        // antimeridian is cut at ±180; the service-area check keeps feeds far from both.
        if ($minLat === -90.0 || $maxLat === 90.0) {
            return ['min_lat' => $minLat, 'max_lat' => $maxLat, 'min_lng' => -180.0, 'max_lng' => 180.0];
        }

        return [
            'min_lat' => $minLat,
            'max_lat' => $maxLat,
            'min_lng' => max(-180.0, $lng - $dLng),
            'max_lng' => min(180.0, $lng + $dLng),
        ];
    }

    /**
     * The box as a closed WKT polygon in long-lat order, for ST_GeomFromText(..., 4326, 'axis-order=long-lat').
     *
     * @param  array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}  $box
     */
    public static function polygonWkt(array $box): string
    {
        $corners = [
            [$box['min_lng'], $box['min_lat']],
            [$box['max_lng'], $box['min_lat']],
            [$box['max_lng'], $box['max_lat']],
            [$box['min_lng'], $box['max_lat']],
            [$box['min_lng'], $box['min_lat']],
        ];

        return 'POLYGON(('.implode(', ', array_map(fn (array $c) => sprintf('%.7F %.7F', $c[0], $c[1]), $corners)).'))';
    }

    /**
     * Metres as kilometres with one decimal, half away from zero (1249 → 1.2, 1250 → 1.3).
     */
    public static function km(float $meters): float
    {
        return round($meters / 100) / 10;
    }
}
