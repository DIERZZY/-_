<?php

namespace App\Rides;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

final class BookingFlow
{
    private const BOOKING_STATES = [
        'confirm' => 'confirmed',
        'reject' => 'rejected',
        'cancel' => 'cancelled',
        'board' => 'boarded',
        'arrive' => 'completed',
        'no_show' => 'no_show',
    ];

    public function request(int $tripId, int $passenger, array $input, string $key): int
    {
        return DB::transaction(function () use ($tripId, $passenger, $input, $key): int {
            $trip = $this->lockTrip($tripId);
            abort_if((int) $trip->driver_id === $passenger, 403, 'Водитель не может бронировать места в своей поездке.');
            $operation = 'book:'.$tripId;
            $fingerprint = hash('sha256', json_encode([
                (int) $input['from_stop_id'], (int) $input['to_stop_id'], (int) $input['seats'],
                (int) $input['amount_minor'], $input['route_version'],
            ], JSON_THROW_ON_ERROR));
            $previous = DB::table('request_keys')->where('user_id', $passenger)->where('operation', $operation)->where('key', $key)->first();
            if ($previous) {
                abort_if(! hash_equals($previous->fingerprint, $fingerprint), 409, 'Этот ключ запроса использован для другой заявки.');

                return (int) $previous->booking_id;
            }

            abort_if($trip->status !== 'published' || $trip->hidden_at !== null
                || ! CarbonImmutable::parse($trip->starts_at)->isFuture()
                || DB::table('users')->where('id', $trip->driver_id)->whereNotNull('suspended_at')->exists(), 409, 'Приём заявок на эту поездку закрыт.');
            $stops = DB::table('trip_stops')->where('trip_id', $tripId)->whereIn('id', [$input['from_stop_id'], $input['to_stop_id']])->get()->keyBy('id');
            $from = $stops->get($input['from_stop_id']);
            $to = $stops->get($input['to_stop_id']);
            abort_if(! $from || ! $to || $from->position >= $to->position, 422, 'Выберите остановки этой поездки в порядке движения.');
            $seats = (int) $input['seats'];
            abort_if($seats > Inventory::available($trip, $from->position, $to->position), 409, 'На этом участке уже недостаточно мест.');
            abort_if(DB::table('bookings')->where('trip_id', $tripId)->where('passenger_id', $passenger)
                ->whereIn('status', ['requested', 'confirmed', 'boarded'])->exists(), 409, 'У вас уже есть активная заявка на эту поездку.');

            $price = (int) DB::table('trip_legs')->where('trip_id', $tripId)->where('position', '>=', $from->position)
                ->where('position', '<', $to->position)->sum('price_minor');
            $amount = $price * $seats;
            abort_if((int) $input['amount_minor'] !== $amount || $input['route_version'] !== $trip->route_version, 409, 'Цена изменилась. Обновите карточку поездки.');
            $id = (int) DB::table('bookings')->insertGetId([
                'trip_id' => $tripId,
                'passenger_id' => $passenger,
                'from_stop_id' => $from->id,
                'to_stop_id' => $to->id,
                'from_position' => $from->position,
                'to_position' => $to->position,
                'seats' => $seats,
                'price_minor' => $price,
                'amount_minor' => $amount,
                'route_version' => $trip->route_version,
                'status' => 'requested',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('request_keys')->insert([
                'user_id' => $passenger, 'booking_id' => $id, 'operation' => $operation, 'key' => $key,
                'fingerprint' => $fingerprint, 'created_at' => now(),
            ]);
            RideEvents::record($tripId, $id, $passenger, 'requested');
            RideEvents::notice((int) $trip->driver_id, $id, 'Получена новая заявка на поездку.');

            return $id;
        }, attempts: 3);
    }

    public function changeBooking(int $id, int $actor, string $action): void
    {
        DB::transaction(function () use ($id, $actor, $action): void {
            $before = DB::table('bookings')->where('id', $id)->first();
            abort_if(! $before, 404, 'Заявка не найдена.');
            // Все изменения вместимости используют блокировку поездки перед чтением заявок.
            $trip = $this->lockTrip((int) $before->trip_id);
            $booking = DB::table('bookings')->where('id', $id)->first();
            $driver = (int) $trip->driver_id === $actor;
            abort_if(! $driver && (int) $booking->passenger_id !== $actor, 404, 'Заявка не найдена.');
            abort_if(! $driver && $action !== 'cancel', 403, 'Это действие доступно водителю.');
            $next = self::BOOKING_STATES[$action];
            if ($booking->status === $next) {
                return;
            }

            $pickup = DB::table('trip_stops')->where('id', $booking->from_stop_id)->value('planned_at');
            abort_unless(in_array($action, self::actions($trip, $booking, $driver, $pickup), true), 409, 'Действие недоступно в текущем состоянии заявки.');
            if ($action === 'confirm') {
                abort_if((int) $booking->seats > Inventory::available($trip, $booking->from_position, $booking->to_position), 409, 'На этом участке уже недостаточно мест.');
            }
            if ($action === 'board') {
                abort_if(BookingPayments::awaitingPayment($id), 409, 'Дождитесь подтверждения онлайн-платежа перед отметкой посадки.');
            }

            $this->changeBookingStatus($booking, $next, $actor);
            RideEvents::notice($driver ? (int) $booking->passenger_id : (int) $trip->driver_id, $id, self::bookingNotice($next));
        }, attempts: 3);
    }

    public static function actions(object $trip, object $booking, bool $driver, string $pickup): array
    {
        $open = $trip->status === 'published' && ! $trip->hidden_at && CarbonImmutable::parse($trip->starts_at)->isFuture();
        $active = in_array($trip->status, ['published', 'in_progress'], true);
        $beforePickup = CarbonImmutable::parse($pickup)->isFuture();

        return match ($booking->status) {
            'requested' => $open ? ($driver ? ['confirm', 'reject'] : ['cancel']) : [],
            'confirmed' => ! $active ? [] : (
                $driver
                    ? array_merge(['cancel'], $trip->status === 'in_progress' ? ($beforePickup ? ['board'] : ['board', 'no_show']) : [])
                    : ($beforePickup ? ['cancel'] : [])
            ),
            'boarded' => $driver && $trip->status === 'in_progress' ? ['arrive'] : [],
            default => [],
        };
    }

    public function changeTrip(int $id, int $actor, string $action, ?string $reason): void
    {
        DB::transaction(function () use ($id, $actor, $action, $reason): void {
            $trip = $this->lockTrip($id);
            abort_if((int) $trip->driver_id !== $actor, 404, 'Поездка не найдена.');
            $statuses = [
                'start' => ['published', 'in_progress'],
                'finish' => ['in_progress', 'completed'],
                'cancel' => ['published', 'cancelled'],
                'abort' => ['in_progress', 'interrupted'],
            ];
            [$required, $next] = $statuses[$action];
            if ($trip->status === $next) {
                return;
            }
            abort_if($trip->status !== $required, 409, 'Действие недоступно в текущем состоянии поездки.');
            if ($action === 'start') {
                abort_if(CarbonImmutable::parse($trip->starts_at)->isFuture(), 409, 'Отметить выезд можно с запланированного времени.');
                $this->expireRequests($id);
            }
            if ($action === 'finish') {
                abort_if(DB::table('bookings')->where('trip_id', $id)->whereIn('status', ['confirmed', 'boarded'])->exists(),
                    409, 'Сначала отметьте итог каждой подтверждённой заявки.');
            }
            if ($action === 'cancel' || $action === 'abort') {
                $this->closeBookings($id, $next, $actor, $reason);
            }
            DB::table('trips')->where('id', $id)->update(['status' => $next, 'updated_at' => now()]);
            RideEvents::record($id, null, $actor, $next, $reason);
        }, attempts: 3);
    }

    public function expire(): void
    {
        $old = now()->subHours((int) config('rides.overdue_hours'));
        DB::table('trips')->whereIn('status', ['published', 'in_progress'])->where('starts_at', '<=', now())
            ->where(fn ($query) => $query->where('ends_at', '<=', $old)
                ->orWhereExists(fn ($pending) => $pending->selectRaw('1')->from('bookings')->whereColumn('bookings.trip_id', 'trips.id')->where('bookings.status', 'requested')))
            ->select('id')->chunkById(100, function ($trips) use ($old): void {
                foreach ($trips as $item) {
                    DB::transaction(function () use ($item, $old): void {
                        $trip = $this->lockTrip((int) $item->id);
                        if ($trip->status === 'published' && ! CarbonImmutable::parse($trip->starts_at)->isFuture()) {
                            $this->expireRequests((int) $trip->id);
                            if (CarbonImmutable::parse($trip->ends_at)->lessThanOrEqualTo($old)) {
                                $this->closeBookings((int) $trip->id, 'cancelled', null, 'Водитель не отметил выезд.');
                                DB::table('trips')->where('id', $trip->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
                                RideEvents::record((int) $trip->id, null, null, 'cancelled', 'Водитель не отметил выезд.');
                            }
                        }
                        if ($trip->status === 'in_progress' && CarbonImmutable::parse($trip->ends_at)->lessThanOrEqualTo($old)) {
                            $report = ['target_type' => 'trip', 'target_id' => $trip->id, 'body' => 'Автоматическая проверка. Поездка давно в статусе «В пути».'];
                            if (! DB::table('ride_reports')->where($report)->exists()) {
                                DB::table('ride_reports')->insert($report + ['created_at' => now()]);
                            }
                        }
                    }, attempts: 3);
                }
            });
    }

    public function participants(int $id, int $user): stdClass
    {
        $booking = DB::table('bookings')->join('trips', 'trips.id', '=', 'bookings.trip_id')
            ->join('users as passengers', 'passengers.id', '=', 'bookings.passenger_id')
            ->where('bookings.id', $id)->where(fn ($query) => $query->where('bookings.passenger_id', $user)->orWhere('trips.driver_id', $user))
            ->select('bookings.*', 'trips.driver_id', 'trips.starts_at', 'trips.hidden_at', 'trips.status as trip_status', 'passengers.name as passenger_name')->first();
        abort_if(! $booking, 404, 'Заявка не найдена.');

        return $booking;
    }

    private function lockTrip(int $id): stdClass
    {
        $trip = DB::table('trips')->where('id', $id)->lockForUpdate()->first();
        abort_if(! $trip, 404, 'Поездка не найдена.');

        return $trip;
    }

    private function closeBookings(int $trip, string $status, ?int $actor, ?string $reason): void
    {
        $bookings = DB::table('bookings')->where('trip_id', $trip)->whereIn('status', ['requested', 'confirmed', 'boarded'])->get();
        foreach ($bookings as $booking) {
            $this->changeBookingStatus($booking, $status, $actor, $reason);
            RideEvents::notice((int) $booking->passenger_id, (int) $booking->id, self::bookingNotice($status));
        }
    }

    private function expireRequests(int $id): void
    {
        foreach (DB::table('bookings')->where('trip_id', $id)->where('status', 'requested')->get() as $booking) {
            $this->changeBookingStatus($booking, 'expired', null);
            RideEvents::notice((int) $booking->passenger_id, (int) $booking->id, self::bookingNotice('expired'));
        }
    }

    private function changeBookingStatus(object $booking, string $status, ?int $actor, ?string $reason = null): void
    {
        DB::table('bookings')->where('id', $booking->id)->update(['status' => $status, 'updated_at' => now()]);
        RideEvents::record((int) $booking->trip_id, (int) $booking->id, $actor, $status, $reason);
    }

    private static function bookingNotice(string $status): string
    {
        return match ($status) {
            'confirmed' => 'Водитель подтвердил заявку. В брони доступны точки встречи.',
            'rejected' => 'Водитель отклонил заявку.',
            'cancelled' => 'Бронь отменена.',
            'boarded' => 'Водитель отметил посадку.',
            'completed' => 'Водитель отметил прибытие. Можно оставить отзыв.',
            'expired' => 'Срок рассмотрения заявки истёк.',
            'no_show' => 'Водитель отметил неявку. Если это ошибка, отправьте жалобу.',
            'interrupted' => 'Поездка прервана.',
            default => 'Статус заявки обновлён.',
        };
    }
}
