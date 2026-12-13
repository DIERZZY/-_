<?php

namespace App\Rides;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class OsrmPlanner implements RoutePlanner
{
    public function route(array $points): array
    {
        $coordinates = implode(';', array_map(
            fn (array $point) => number_format($point['lng'], 6, '.', '').','.number_format($point['lat'], 6, '.', ''),
            $points,
        ));

        try {
            $response = Http::acceptJson()->connectTimeout(2)->timeout((int) config('rides.router_timeout'))
                ->get(rtrim((string) config('rides.router_url'), '/').'/route/v1/driving/'.$coordinates, [
                    'overview' => 'simplified',
                    'geometries' => 'geojson',
                    'exclude' => 'toll',
                    'radiuses' => implode(';', array_fill(0, count($points), '300')),
                ]);
        } catch (ConnectionException) {
            abort(503, 'Маршрутизатор временно недоступен. Черновик сохранён.');
        }

        if (in_array($response->json('code'), ['NoRoute', 'NoSegment'], true)) {
            throw ValidationException::withMessages(['stops' => 'Маршрут не найден. Проверьте точки встречи рядом с автомобильной дорогой.']);
        }

        $route = $response->json('routes.0');
        if (! $response->ok() || $response->json('code') !== 'Ok' || ! is_array($route)
            || count($route['legs'] ?? []) !== count($points) - 1 || count($route['geometry']['coordinates'] ?? []) < 2) {
            abort(503, 'Маршрутизатор не вернул пригодный маршрут. Черновик сохранён.');
        }

        return [
            'legs' => array_map(fn (array $leg) => [
                'distance_m' => max(1, (int) round($leg['distance'])),
                'duration_s' => max(1, (int) round($leg['duration'])),
            ], $route['legs']),
            'geometry' => $route['geometry']['coordinates'],
        ];
    }
}
