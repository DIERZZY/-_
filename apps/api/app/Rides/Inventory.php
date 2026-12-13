<?php

namespace App\Rides;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class Inventory
{
    /** Место учитывается на отрезках [from, to). На остановке высадки его можно занять снова. */
    public static function available(object $trip, int $from, int $to, ?Collection $confirmed = null): int
    {
        $confirmed ??= DB::table('bookings')->where('trip_id', $trip->id)->where('status', 'confirmed')->get();
        $free = (int) $trip->offered_seats;
        for ($position = $from; $position < $to; $position++) {
            $occupied = $confirmed->filter(fn ($booking) => $booking->from_position <= $position && $booking->to_position > $position)->sum('seats');
            $free = min($free, (int) $trip->offered_seats - (int) $occupied);
        }

        return max(0, $free);
    }
}
