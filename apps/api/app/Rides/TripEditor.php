<?php

namespace App\Rides;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class TripEditor
{
    public function __construct(private RoutePlanner $planner) {}

    public function save(int $driver, array $input, ?int $id = null): int
    {
        $stops = collect($input['stops']);
        $places = DB::table('places')->whereIn('id', $stops->pluck('place_id'))->get()->keyBy('id');
        $firstPlace = $places->get($stops[0]['place_id']);
        $departure = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $input['departure_local'], $firstPlace->timezone)->utc();
        if (! $departure->isFuture() || $departure->greaterThan(now()->addDays(180))) {
            throw ValidationException::withMessages(['departure_local' => 'Укажите дату выезда в пределах ближайших 180 дней.']);
        }
        $stops->each(function (array $stop, int $position) use ($places): void {
            $place = $places->get($stop['place_id']);
            if ($this->distance($place, $stop) > $place->radius_m) {
                throw ValidationException::withMessages(['stops.'.$position.'.lat' => 'Точка встречи слишком далеко от выбранного населённого пункта.']);
            }
        });

        return DB::transaction(function () use ($driver, $input, $id, $stops, $departure): int {
            if (isset($input['vehicle'])) {
                DB::table('users')->where('id', $driver)->lockForUpdate()->first();
            }
            $trip = $id ? $this->draft($id, $driver, lock: true) : null;
            abort_if($trip && (int) $trip->revision !== (int) ($input['revision'] ?? 0), 409, 'Черновик изменился. Обновите страницу.');
            $vehicle = isset($input['vehicle'])
                ? $this->vehicleFromDraft($driver, $input['vehicle'])
                : $this->vehicle((int) $input['vehicle_id'], $driver);
            if ($input['offered_seats'] > $vehicle->seats) {
                throw ValidationException::withMessages(['offered_seats' => 'Число мест превышает вместимость автомобиля.']);
            }
            $fields = [
                'vehicle_id' => $vehicle->id,
                'status' => 'draft',
                'offered_seats' => $input['offered_seats'],
                'stop_count' => $stops->count(),
                'starts_at' => $departure,
                'notes' => $input['notes'] ?? '',
                'revision' => $trip ? $trip->revision + 1 : 1,
                'route_version' => null,
                'quoted_at' => null,
                'ends_at' => null,
                'distance_m' => null,
                'duration_s' => null,
                'geometry' => null,
                'vehicle_snapshot' => null,
                'fuel_rate_id' => null,
                'updated_at' => now(),
            ];
            if ($id === null) {
                $id = (int) DB::table('trips')->insertGetId($fields + ['driver_id' => $driver, 'created_at' => now()]);
            } else {
                DB::table('trips')->where('id', $id)->update($fields);
                DB::table('trip_legs')->where('trip_id', $id)->delete();
                DB::table('trip_stops')->where('trip_id', $id)->delete();
            }

            DB::table('trip_stops')->insert($stops->values()->map(fn (array $stop, int $i) => [
                'trip_id' => $id,
                'place_id' => $stop['place_id'],
                'position' => $i,
                'meeting_point' => $stop['meeting_point'],
                'lat' => $stop['lat'],
                'lng' => $stop['lng'],
                'planned_at' => $i === 0 ? $departure : null,
            ])->all());

            return $id;
        });
    }

    /** Повторное сохранение черновика использует автомобиль с теми же данными. */
    private function vehicleFromDraft(int $driver, array $data): object
    {
        $attributes = $data + ['user_id' => $driver];
        $vehicle = DB::table('vehicles')->where($attributes)->whereNull('archived_at')->orderBy('id')->first();
        if ($vehicle) {
            return $vehicle;
        }

        $id = (int) DB::table('vehicles')->insertGetId($attributes + ['created_at' => now(), 'updated_at' => now()]);

        return $this->vehicle($id, $driver);
    }

    public function quote(int $id, int $driver): void
    {
        $trip = $this->draft($id, $driver);
        $vehicle = $this->vehicle((int) $trip->vehicle_id, $driver);
        $fuel = $this->fuel($vehicle->fuel_type);
        $stops = DB::table('trip_stops')->where('trip_id', $id)->orderBy('position')->get();
        $points = $stops->map(fn ($stop) => ['lat' => (float) $stop->lat, 'lng' => (float) $stop->lng])->all();
        // Маршрутизатор вызывается до транзакции. После блокировки сверяем ревизию черновика.
        $route = $this->planner->route($points);

        DB::transaction(function () use ($id, $driver, $trip, $vehicle, $fuel, $stops, $route): void {
            $current = $this->draft($id, $driver, lock: true);
            abort_if($current->revision !== $trip->revision, 409, 'Черновик изменился во время расчёта. Повторите расчёт.');
            abort_if(! CarbonImmutable::parse($current->starts_at)->isFuture(), 409, 'Дата отправления уже прошла.');
            abort_if($current->offered_seats > $vehicle->seats, 422, 'Число мест превышает вместимость автомобиля.');
            DB::table('trip_legs')->where('trip_id', $id)->delete();
            $elapsed = 0;
            $departure = CarbonImmutable::parse($trip->starts_at, 'UTC');
            $legs = [];
            foreach ($route['legs'] as $position => $leg) {
                $elapsed += $leg['duration_s'];
                $legs[] = $leg + [
                    'trip_id' => $id,
                    'position' => $position,
                    'price_minor' => Price::perSeat($leg['distance_m'], (int) $vehicle->consumption_ml, (int) $fuel->price_minor, (int) $trip->offered_seats),
                ];
                DB::table('trip_stops')->where('id', $stops[$position + 1]->id)->update(['planned_at' => $departure->addSeconds($elapsed)]);
            }
            DB::table('trip_legs')->insert($legs);
            DB::table('trips')->where('id', $id)->update([
                'fuel_rate_id' => $fuel->id,
                'route_version' => (string) Str::uuid(),
                'quoted_at' => now(),
                'ends_at' => $departure->addSeconds($elapsed),
                'distance_m' => array_sum(array_column($legs, 'distance_m')),
                'duration_s' => $elapsed,
                'geometry' => json_encode($route['geometry'], JSON_THROW_ON_ERROR),
                'vehicle_snapshot' => json_encode($this->snapshot($vehicle), JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        });
    }

    public function publish(int $id, int $driver, string $version): void
    {
        DB::transaction(function () use ($id, $driver, $version): void {
            DB::table('users')->where('id', $driver)->lockForUpdate()->first();
            $trip = DB::table('trips')->where('id', $id)->where('driver_id', $driver)->lockForUpdate()->first();
            abort_if(! $trip, 404, 'Черновик не найден.');
            if ($trip->status === 'published' && $trip->route_version === $version) {
                return;
            }
            abort_if($trip->status !== 'draft', 409, 'Поездку нельзя опубликовать из её текущего состояния.');
            abort_if(! CarbonImmutable::parse($trip->starts_at)->isFuture(), 409, 'Дата отправления уже прошла.');
            $vehicle = $this->vehicle((int) $trip->vehicle_id, $driver);
            $fuel = $this->fuel($vehicle->fuel_type);
            abort_if($trip->route_version !== $version || ! $trip->quoted_at
                || CarbonImmutable::parse($trip->quoted_at)->lessThan(now()->subMinutes((int) config('rides.quote_minutes')))
                || (int) $trip->fuel_rate_id !== (int) $fuel->id
                || json_decode($trip->vehicle_snapshot, true) != $this->snapshot($vehicle), 409, 'Данные для расчёта изменились. Пересчитайте маршрут.');
            $overlap = DB::table('trips')->where('driver_id', $driver)->where('id', '<>', $id)
                ->whereIn('status', ['published', 'in_progress'])->where('starts_at', '<', $trip->ends_at)
                ->where('ends_at', '>', $trip->starts_at)->exists();
            abort_if($overlap, 409, 'В это время у водителя уже есть другая поездка.');

            DB::table('trips')->where('id', $id)->update(['status' => 'published', 'updated_at' => now()]);
            RideEvents::record($id, null, $driver, 'published');
        });
    }

    public function copy(int $id, int $driver): int
    {
        $trip = DB::table('trips')->where('id', $id)->where('driver_id', $driver)->first();
        abort_if(! $trip, 404, 'Поездка не найдена.');
        $stops = TripView::stops()->where('trip_id', $id)->get();
        $input = [
            'vehicle_id' => $trip->vehicle_id,
            'offered_seats' => $trip->offered_seats,
            'notes' => $trip->notes,
            'departure_local' => CarbonImmutable::now($stops[0]->timezone)->addDay()->setTime(9, 0)->format('Y-m-d\TH:i'),
            'stops' => $stops->map(fn ($stop) => (array) $stop)->all(),
        ];

        return $this->save($driver, $input);
    }

    private function draft(int $id, int $driver, bool $lock = false): stdClass
    {
        $query = DB::table('trips')->where('id', $id)->where('driver_id', $driver);
        $trip = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if(! $trip, 404, 'Черновик не найден.');
        abort_if($trip->status !== 'draft', 409, 'Изменять можно только черновик поездки.');

        return $trip;
    }

    private function vehicle(int $id, int $driver): stdClass
    {
        $vehicle = DB::table('vehicles')->where('id', $id)->where('user_id', $driver)->whereNull('archived_at')->first();
        abort_if(! $vehicle, 422, 'Выберите действующий автомобиль из своего профиля.');

        return $vehicle;
    }

    private function fuel(string $type): stdClass
    {
        $fuel = DB::table('fuel_rates')->where('fuel_type', $type)->where('effective_at', '<=', now())
            ->orderByDesc('effective_at')->orderByDesc('id')->first();
        abort_if(! $fuel, 503, 'Для этого вида топлива пока нет действующей записи справочника.');

        return $fuel;
    }

    private function snapshot(object $vehicle): array
    {
        return [
            'make' => $vehicle->make,
            'model' => $vehicle->model,
            'color' => $vehicle->color,
            'seats' => (int) $vehicle->seats,
            'fuel_type' => $vehicle->fuel_type,
            'consumption_ml' => (int) $vehicle->consumption_ml,
        ];
    }

    private function distance(object $place, array $point): float
    {
        $latitude = deg2rad((float) $place->lat);
        $targetLatitude = deg2rad((float) $point['lat']);
        $longitudeGap = deg2rad((float) $point['lng'] - (float) $place->lng);
        $a = sin(($targetLatitude - $latitude) / 2) ** 2 + cos($latitude) * cos($targetLatitude) * sin($longitudeGap / 2) ** 2;

        return 12_742_000 * asin(sqrt(min(1, $a)));
    }
}
