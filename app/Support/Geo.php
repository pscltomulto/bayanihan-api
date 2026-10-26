<?php

namespace App\Support;

use MatanYadaev\EloquentSpatial\Objects\Point;

/**
 * Spherical-earth helpers for the approximate point and the feed box.
 * Pure math, no database.
 */
final class Geo
{
    public const EARTH_RADIUS_M = 6_371_008.8;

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

        return [
            'min_lat' => $lat - $dLat,
            'max_lat' => $lat + $dLat,
            'min_lng' => $lng - $dLng,
            'max_lng' => $lng + $dLng,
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
    public static function km(int $meters): float
    {
        return round($meters / 100) / 10;
    }
}
