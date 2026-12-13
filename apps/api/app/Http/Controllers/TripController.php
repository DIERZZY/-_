<?php

namespace App\Http\Controllers;

use App\Http\Requests\DraftTripRequest;
use App\Rides\BookingFlow;
use App\Rides\TripEditor;
use App\Rides\TripSearch;
use App\Rides\TripView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class TripController
{
    public function __construct(private TripView $view) {}

    public function index(Request $request, TripSearch $search): JsonResponse
    {
        $input = $request->validate([
            'from_id' => ['required_with:to_id,date', 'integer', 'exists:places,id'],
            'to_id' => ['required_with:from_id,date', 'integer', 'different:from_id', 'exists:places,id'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'seats' => ['sometimes', 'integer', 'between:1,8'],
            'sort' => ['sometimes', Rule::in(['price', 'time'])],
            'limit' => ['sometimes', 'integer', 'between:1,20'],
            'page' => ['sometimes', 'integer', 'between:1,1000'],
        ]);

        return response()->json($search->search($input, $request->user()?->id));
    }

    public function show(Request $request, int $trip): JsonResponse
    {
        $input = $request->validate(['from_stop_id' => ['required_with:to_stop_id', 'integer'], 'to_stop_id' => ['required_with:from_stop_id', 'integer']]);

        return response()->json(['data' => $this->view->one($trip, $request->user()?->id, $input['from_stop_id'] ?? null, $input['to_stop_id'] ?? null)]);
    }

    public function mine(Request $request): JsonResponse
    {
        $user = $request->user()->id;
        $trips = TripView::query()->where('driver_id', $user)->orderByDesc('trips.id')->paginate(15);

        return response()->json([
            'data' => $this->view->many(collect($trips->items()), $user),
            'meta' => ['current_page' => $trips->currentPage(), 'last_page' => $trips->lastPage(), 'total' => $trips->total()],
        ]);
    }

    public function create(DraftTripRequest $request, TripEditor $editor): JsonResponse
    {
        $user = $request->user()->id;
        $id = $editor->save($user, $request->validated());

        return response()->json(['data' => $this->view->one($id, $user)], 201);
    }

    public function update(DraftTripRequest $request, TripEditor $editor, int $trip): JsonResponse
    {
        $user = $request->user()->id;
        $editor->save($user, $request->validated(), $trip);

        return response()->json(['data' => $this->view->one($trip, $user)]);
    }

    public function quote(Request $request, TripEditor $editor, int $trip): JsonResponse
    {
        $user = $request->user()->id;
        $editor->quote($trip, $user);

        return response()->json(['data' => $this->view->one($trip, $user)]);
    }

    public function publish(Request $request, TripEditor $editor, int $trip): JsonResponse
    {
        $input = $request->validate(['route_version' => ['required', 'uuid']]);
        $user = $request->user()->id;
        $editor->publish($trip, $user, $input['route_version']);

        return response()->json(['data' => $this->view->one($trip, $user)]);
    }

    public function transition(Request $request, BookingFlow $flow, int $trip): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['start', 'finish', 'cancel', 'abort'])],
            'reason' => ['required_if:action,cancel,abort', 'nullable', 'string', 'max:250'],
        ]);
        $user = $request->user()->id;
        $flow->changeTrip($trip, $user, $input['action'], $input['reason'] ?? null);

        return response()->json(['data' => $this->view->one($trip, $user)]);
    }

    public function copy(Request $request, TripEditor $editor, int $trip): JsonResponse
    {
        $user = $request->user()->id;

        return response()->json(['data' => $this->view->one($editor->copy($trip, $user), $user)], 201);
    }
}
