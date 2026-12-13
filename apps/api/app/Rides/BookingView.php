<?php

namespace App\Rides;

use Illuminate\Support\Facades\DB;

final class BookingView
{
    public function __construct(private BookingFlow $flow, private TripView $trips, private BookingPayments $payments) {}

    public function one(int $id, int $user): array
    {
        $booking = $this->flow->participants($id, $user);
        $driver = (int) $booking->driver_id === $user;
        $stops = TripView::stops()->whereIn('trip_stops.id', [$booking->from_stop_id, $booking->to_stop_id])->get()->keyBy('id');
        $from = $stops->get($booking->from_stop_id);
        $to = $stops->get($booking->to_stop_id);
        $private = $driver || in_array($booking->status, ['confirmed', 'boarded', 'completed'], true);
        $trip = (object) ['status' => $booking->trip_status, 'starts_at' => $booking->starts_at, 'hidden_at' => $booking->hidden_at];
        $payment = $this->payments->summary($booking, $user, $from->planned_at);
        $actions = BookingFlow::actions($trip, $booking, $driver, $from->planned_at);
        if (in_array($payment['status'], ['creating', 'pending', 'review'], true)) {
            $actions = array_values(array_diff($actions, ['board']));
        }

        return [
            'id' => (int) $booking->id,
            'status' => $booking->status,
            'trip' => $this->trips->one((int) $booking->trip_id, $user, (int) $from->id, (int) $to->id, participant: true),
            'passenger' => ['id' => (int) $booking->passenger_id, 'name' => $booking->passenger_name],
            'from' => TripView::stop($from, $private),
            'to' => TripView::stop($to, $private),
            'seats' => (int) $booking->seats,
            'amount_minor' => (int) $booking->amount_minor,
            'currency' => $booking->currency,
            'role' => $driver ? 'driver' : 'passenger',
            'actions' => $actions,
            'payment' => $payment,
            'can_message' => self::canMessage($booking->status),
            'can_read_messages' => self::canReadMessages($booking->status),
            'can_review' => $booking->status === 'completed' && ! DB::table('ride_reviews')->where('booking_id', $id)->where('author_id', $user)->exists(),
            'history' => DB::table('ride_history')->where('booking_id', $id)->orderBy('id')->get(['status', 'reason', 'created_at'])->map(fn ($event) => [
                'status' => $event->status, 'reason' => $event->reason, 'created_at' => TripView::date($event->created_at),
            ])->all(),
            'created_at' => TripView::date($booking->created_at),
        ];
    }

    public static function canMessage(string $status): bool
    {
        return in_array($status, ['confirmed', 'boarded'], true);
    }

    public static function canReadMessages(string $status): bool
    {
        return self::canMessage($status) || in_array($status, ['completed', 'no_show', 'interrupted', 'cancelled'], true);
    }
}
