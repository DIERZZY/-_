<?php

namespace App\Rides;

interface RoutePlanner
{
    /**
     * @param  list<array{lat: float, lng: float}>  $points  WGS84, in the driver's order.
     * @return array{legs: list<array{distance_m: int, duration_s: int}>, geometry: list<array{float, float}>}
     */
    public function route(array $points): array;
}
