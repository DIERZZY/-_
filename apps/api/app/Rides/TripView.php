<?php

namespace App\Rides;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final class TripView
{
    public static function place(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'name' => $row->name,
            'region' => $row->region,
            'timezone' => $row->timezone,
            'lat' => (float) $row->lat,
            'lng' => (float) $row->lng,
        ];
    }

    public static function stop(object $row, bool $private = false): array
    {
        $stop = [
            'id' => (int) $row->id,
            'position' => (int) $row->position,
            'place' => self::place((object) [
                'id' => $row->place_id,
                'name' => $row->place_name,
                'region' => $row->region,
                'timezone' => $row->timezone,
                'lat' => $row->place_lat,
                'lng' => $row->place_lng,
            ]),
            'planned_at' => self::date($row->planned_at),
        ];
        if ($private) {
            $stop += ['meeting_point' => $row->meeting_point, 'lat' => (float) $row->lat, 'lng' => (float) $row->lng];
        }

        return $stop;
    }

    public static function stops()
    {
        return DB::table('trip_stops')
            ->join('places', 'places.id', '=', 'trip_stops.place_id')
            ->select('trip_stops.*', 'places.name as place_name', 'places.region', 'places.timezone', 'places.lat as place_lat', 'places.lng as place_lng')
            ->orderBy('trip_stops.position');
    }

    public static function date(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->utc()->toIso8601String();
    }

    public function one(int $id, ?int $viewer = null, ?int $from = null, ?int $to = null, bool $participant = false): array
    {
        $query = self::query()->where('trips.id', $id);
        if (! $participant) {
            $query->where(function ($visibility) use ($viewer): void {
                $visibility->where(fn ($public) => self::public($public));
                if ($viewer !== null) {
                    $visibility->orWhere('trips.driver_id', $viewer);
                }
            });
        }
        $trip = $query->first();
        abort_if($trip === null, 404, 'Поездка не найдена.');
        $trip->selected_from = $from;
        $trip->selected_to = $to;

        return $this->many(collect([$trip]), $viewer)[0];
    }

    public static function query()
    {
        return DB::table('trips')->join('users as drivers', 'drivers.id', '=', 'trips.driver_id')
            ->join('vehicles', 'vehicles.id', '=', 'trips.vehicle_id')
            ->select('trips.*', 'drivers.name as driver_name', 'vehicles.make', 'vehicles.model', 'vehicles.color');
    }

    public static function public($query)
    {
        return $query->where('trips.status', 'published')->whereNull('trips.hidden_at')->whereNull('drivers.suspended_at');
    }

    public function many(Collection $trips, ?int $viewer = null): array
    {
        if ($trips->isEmpty()) {
            return [];
        }
        $ids = $trips->pluck('id');
        $stops = self::stops()->whereIn('trip_stops.trip_id', $ids)->get()->groupBy('trip_id');
        $legs = DB::table('trip_legs')->whereIn('trip_id', $ids)->orderBy('position')->get()->groupBy('trip_id');
        $bookings = DB::table('bookings')->whereIn('trip_id', $ids)->where('status', 'confirmed')->get()->groupBy('trip_id');
        $ratings = DB::table('ride_reviews')->whereIn('recipient_id', $trips->pluck('driver_id')->unique())
            ->whereNull('hidden_at')->groupBy('recipient_id')->selectRaw('recipient_id, avg(rating) as score, count(*) as total')->get()->keyBy('recipient_id');

        return $trips->map(function (stdClass $trip) use ($viewer, $stops, $legs, $bookings, $ratings): array {
            $tripStops = $stops->get($trip->id)->values();
            $from = isset($trip->selected_from) ? $tripStops->firstWhere('id', $trip->selected_from) : $tripStops->first();
            $to = isset($trip->selected_to) ? $tripStops->firstWhere('id', $trip->selected_to) : $tripStops->last();
            abort_if(! $from || ! $to || $from->position >= $to->position, 422, 'Выберите остановки в порядке движения.');
            $selected = $legs->get($trip->id, collect())->filter(fn ($leg) => $leg->position >= $from->position && $leg->position < $to->position);
            $own = $viewer !== null && $viewer === (int) $trip->driver_id;
            $rating = $ratings->get($trip->driver_id);
            $snapshot = $trip->vehicle_snapshot ? json_decode($trip->vehicle_snapshot, true, flags: JSON_THROW_ON_ERROR) : [];
            $available = Inventory::available($trip, (int) $from->position, (int) $to->position, $bookings->get($trip->id, collect()));
            $data = [
                'id' => (int) $trip->id,
                'status' => $trip->status,
                'driver' => ['id' => (int) $trip->driver_id, 'name' => $trip->driver_name, 'rating' => $rating ? round((float) $rating->score, 1) : null, 'reviews_count' => (int) ($rating->total ?? 0)],
                'vehicle' => ['id' => (int) $trip->vehicle_id, 'make' => $snapshot['make'] ?? $trip->make, 'model' => $snapshot['model'] ?? $trip->model, 'color' => $snapshot['color'] ?? $trip->color],
                'notes' => $trip->notes,
                'offered_seats' => (int) $trip->offered_seats,
                'stops' => $tripStops->map(fn ($stop) => self::stop($stop, $own))->all(),
                'segment' => ['from' => self::stop($from, $own), 'to' => self::stop($to, $own), 'price_minor' => (int) $selected->sum('price_minor'), 'free_seats' => $available],
                'distance_m' => $selected->isEmpty() ? null : (int) $selected->sum('distance_m'),
                'duration_s' => $selected->isEmpty() ? null : (int) $selected->sum('duration_s'),
                'route_version' => $trip->route_version,
                'starts_at' => self::date($trip->starts_at),
                'bookable' => $trip->status === 'published' && $trip->hidden_at === null && CarbonImmutable::parse($trip->starts_at)->isFuture() && $available > 0,
                'own' => $own,
            ];
            if ($own) {
                $data['revision'] = (int) $trip->revision;
                $data['geometry'] = $trip->geometry ? json_decode($trip->geometry, true, flags: JSON_THROW_ON_ERROR) : [];
                $data['actions'] = match ($trip->status) {
                    'draft' => ['edit'],
                    'published' => CarbonImmutable::parse($trip->starts_at)->isFuture() ? ['cancel'] : ['start', 'cancel'],
                    'in_progress' => ['finish', 'abort'],
                    default => ['copy'],
                };
            }

            return $data;
        })->all();
    }
}
