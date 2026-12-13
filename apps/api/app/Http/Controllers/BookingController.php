<?php

namespace App\Http\Controllers;

use App\Rides\BookingFlow;
use App\Rides\BookingView;
use App\Rides\TripView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class BookingController
{
    public function __construct(private BookingFlow $flow, private BookingView $view) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['role' => ['nullable', Rule::in(['driver', 'passenger'])]]);
        $user = $request->user()->id;
        $query = DB::table('bookings')->join('trips', 'trips.id', '=', 'bookings.trip_id')->select('bookings.id');
        if ($request->query('role') === 'driver') {
            $query->where('trips.driver_id', $user);
        } else {
            $query->where('bookings.passenger_id', $user);
        }
        $query->when($request->integer('trip_id'), fn ($builder, $trip) => $builder->where('trips.id', $trip));
        $page = $query->orderByDesc('bookings.id')->paginate(15);

        return response()->json([
            'data' => collect($page->items())->map(fn ($item) => $this->view->one((int) $item->id, $user)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function create(Request $request, int $trip): JsonResponse
    {
        $input = $request->validate([
            'from_stop_id' => ['required', 'integer', 'min:1'],
            'to_stop_id' => ['required', 'integer', 'min:1'],
            'seats' => ['required', 'integer', 'between:1,8'],
            'amount_minor' => ['required', 'integer', 'min:0'],
            'route_version' => ['required', 'uuid'],
        ]);
        $key = $request->header('Idempotency-Key', '');
        abort_unless(preg_match('/^[a-zA-Z0-9._:-]{8,80}$/D', $key) === 1, 422, 'Повторите отправку заявки из карточки поездки.');
        $user = $request->user()->id;

        return response()->json(['data' => $this->view->one($this->flow->request($trip, $user, $input, $key), $user)], 201);
    }

    public function show(Request $request, int $booking): JsonResponse
    {
        return response()->json(['data' => $this->view->one($booking, $request->user()->id)]);
    }

    public function transition(Request $request, int $booking): JsonResponse
    {
        $input = $request->validate(['action' => ['required', Rule::in(['confirm', 'reject', 'cancel', 'board', 'arrive', 'no_show'])]]);
        $user = $request->user()->id;
        $this->flow->changeBooking($booking, $user, $input['action']);

        return response()->json(['data' => $this->view->one($booking, $user)]);
    }

    public function messages(Request $request, int $booking): JsonResponse
    {
        $entry = $this->flow->participants($booking, $request->user()->id);
        abort_unless(BookingView::canReadMessages($entry->status), 403, 'Переписка открывается после подтверждения заявки.');
        $items = DB::table('booking_messages')->join('users', 'users.id', '=', 'booking_messages.author_id')
            ->where('booking_id', $booking)->select('booking_messages.*', 'users.name as author_name')
            ->orderByDesc('booking_messages.id')->limit(100)->get()->reverse()->values()->map(fn ($item) => [
                'id' => (int) $item->id, 'author' => ['id' => (int) $item->author_id, 'name' => $item->author_name],
                'body' => $item->body, 'created_at' => TripView::date($item->created_at),
            ]);

        return response()->json(['data' => $items]);
    }

    public function message(Request $request, int $booking): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:1500']]);
        $user = $request->user()->id;
        $entry = $this->flow->participants($booking, $user);
        DB::transaction(function () use ($data, $user, $booking, $entry): void {
            DB::table('trips')->where('id', $entry->trip_id)->lockForUpdate()->first();
            $current = $this->flow->participants($booking, $user);
            abort_unless(BookingView::canMessage($current->status), 409, 'Переписка закрыта.');
            DB::table('booking_messages')->insert(['booking_id' => $booking, 'author_id' => $user, 'body' => $data['body'], 'created_at' => now()]);
        });

        return response()->json(['message' => 'Сообщение отправлено.'], 201);
    }

    public function review(Request $request, int $booking): JsonResponse
    {
        $input = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'body' => ['required', 'string', 'max:1000']]);
        $user = $request->user()->id;
        $entry = $this->flow->participants($booking, $user);
        abort_unless($entry->status === 'completed', 409, 'Отзыв можно оставить после прибытия.');
        $recipient = (int) $entry->driver_id === $user ? (int) $entry->passenger_id : (int) $entry->driver_id;
        $inserted = DB::table('ride_reviews')->insertOrIgnore([
            'booking_id' => $booking, 'author_id' => $user, 'recipient_id' => $recipient,
            'rating' => $input['rating'], 'body' => $input['body'], 'created_at' => now(),
        ]);
        abort_if($inserted === 0, 409, 'На эту поездку уже оставлен отзыв.');

        return response()->json(['message' => 'Отзыв опубликован.'], 201);
    }
}
