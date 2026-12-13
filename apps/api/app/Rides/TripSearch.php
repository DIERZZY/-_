<?php

namespace App\Rides;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class TripSearch
{
    public function __construct(private TripView $view) {}

    public function search(array $input, ?int $viewer): array
    {
        $query = TripView::public(TripView::query())->where('trips.starts_at', '>', now())
            ->join('trip_stops as f', 'f.trip_id', '=', 'trips.id')
            ->join('trip_stops as t', fn (JoinClause $join) => $join->on('t.trip_id', '=', 'trips.id')->on('t.position', '>', 'f.position'))
            ->addSelect('f.id as selected_from', 't.id as selected_to');

        if (isset($input['from_id'], $input['to_id'])) {
            $query->where('f.place_id', $input['from_id'])->where('t.place_id', $input['to_id']);
        } else {
            $query->where('f.position', 0)->whereRaw('t.position = trips.stop_count - 1');
        }

        if (isset($input['date'], $input['from_id'])) {
            $zone = DB::table('places')->where('id', $input['from_id'])->value('timezone');
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $input['date'], $zone);
            $query->where('f.planned_at', '>=', $day->utc())->where('f.planned_at', '<', $day->addDay()->utc());
        }

        $seats = $input['seats'] ?? 1;
        // Места на участке есть, когда нужная вместимость доступна на каждом его отрезке.
        $query->whereNotExists(fn ($legs) => $legs->selectRaw('1')->from('trip_legs as l')
            ->whereColumn('l.trip_id', 'trips.id')->whereColumn('l.position', '>=', 'f.position')->whereColumn('l.position', '<', 't.position')
            ->whereRaw("trips.offered_seats - coalesce((select sum(b.seats) from bookings b where b.trip_id = l.trip_id and b.status = 'confirmed' and b.from_position <= l.position and b.to_position > l.position), 0) < ?", [$seats]));
        if (($input['sort'] ?? 'time') === 'price') {
            $query->selectRaw('(select coalesce(sum(price_minor), 0) from trip_legs where trip_id = trips.id and position >= f.position and position < t.position) as segment_price')
                ->orderBy('segment_price');
        }
        $page = $query->orderBy('f.planned_at')->orderBy('trips.id')->paginate((int) ($input['limit'] ?? 10));

        return [
            'data' => $this->view->many(collect($page->items()), $viewer),
            'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ];
    }
}
