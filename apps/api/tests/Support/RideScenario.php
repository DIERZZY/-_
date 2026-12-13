<?php

namespace Tests\Support;

use App\Models\User;
use App\Rides\RoutePlanner;
use App\Rides\TripEditor;
use Database\Seeders\CatalogueSeeder;
use Illuminate\Support\Facades\DB;

trait RideScenario
{
    private function ride(User $driver, int $seats = 3, string $departure = '2026-12-13T09:00'): array
    {
        $this->seed(CatalogueSeeder::class);
        $this->app->instance(RoutePlanner::class, new FixedRoutePlanner);
        DB::table('fuel_rates')->insert(['fuel_type' => 'petrol', 'price_minor' => 6500, 'source' => 'Тестовый справочник', 'effective_at' => now()->subDay()]);
        $vehicle = DB::table('vehicles')->insertGetId([
            'user_id' => $driver->id, 'make' => 'Skoda', 'model' => 'Octavia', 'color' => 'Белый',
            'seats' => 4, 'fuel_type' => 'petrol', 'consumption_ml' => 8000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $places = DB::table('places')->whereIn('name', ['Екатеринбург', 'Каменск-Уральский', 'Курган'])->get()->keyBy('name');
        $draft = [
            'vehicle_id' => $vehicle, 'offered_seats' => $seats, 'departure_local' => $departure, 'notes' => 'Тестовый маршрут',
            'stops' => array_map(fn ($name) => [
                'place_id' => (int) $places[$name]->id, 'lat' => $places[$name]->lat, 'lng' => $places[$name]->lng,
                'meeting_point' => 'Частный ориентир '.$name,
            ], ['Екатеринбург', 'Каменск-Уральский', 'Курган']),
        ];
        $editor = app(TripEditor::class);
        $id = $editor->save($driver->id, $draft);
        $editor->quote($id, $driver->id);
        $version = DB::table('trips')->where('id', $id)->value('route_version');
        $editor->publish($id, $driver->id, $version);

        return [
            'id' => $id,
            'version' => $version,
            'stops' => DB::table('trip_stops')->where('trip_id', $id)->orderBy('position')->get(),
            'places' => $places,
            'draft' => $draft,
        ];
    }

    private function requestBody(array $trip, int $from = 0, int $to = 2, int $seats = 1): array
    {
        $price = DB::table('trip_legs')->where('trip_id', $trip['id'])->where('position', '>=', $from)->where('position', '<', $to)->sum('price_minor');

        return [
            'from_stop_id' => $trip['stops'][$from]->id, 'to_stop_id' => $trip['stops'][$to]->id,
            'seats' => $seats, 'amount_minor' => $price * $seats, 'route_version' => $trip['version'],
        ];
    }
}
