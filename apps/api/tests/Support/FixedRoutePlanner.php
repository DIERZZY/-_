<?php

namespace Tests\Support;

use App\Rides\RoutePlanner;

final class FixedRoutePlanner implements RoutePlanner
{
    public function route(array $points): array
    {
        $legs = [];
        for ($i = 1; $i < count($points); $i++) {
            $legs[] = ['distance_m' => 100_000 * $i, 'duration_s' => 3600 * $i];
        }

        return [
            'legs' => $legs,
            'geometry' => array_map(fn (array $point) => [$point['lng'], $point['lat']], $points),
        ];
    }
}
