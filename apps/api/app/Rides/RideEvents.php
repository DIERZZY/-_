<?php

namespace App\Rides;

use App\Jobs\DeliverRideNotice;
use Illuminate\Support\Facades\DB;

final class RideEvents
{
    public static function record(int $trip, ?int $booking, ?int $actor, string $status, ?string $reason = null): void
    {
        DB::table('ride_history')->insert([
            'trip_id' => $trip, 'booking_id' => $booking, 'actor_id' => $actor, 'status' => $status, 'reason' => $reason, 'created_at' => now(),
        ]);
    }

    public static function notice(int $user, ?int $booking, string $body): void
    {
        $id = (int) DB::table('ride_notices')->insertGetId([
            'user_id' => $user, 'booking_id' => $booking, 'body' => $body, 'created_at' => now(),
        ]);
        // Задание записывается в ту же БД и откатывается вместе с переходом состояния.
        dispatch((new DeliverRideNotice($id))->onConnection('database')->beforeCommit());
    }
}
