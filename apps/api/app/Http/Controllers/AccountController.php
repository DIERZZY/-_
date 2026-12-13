<?php

namespace App\Http\Controllers;

use App\Rides\TripView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class AccountController
{
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(),
            'is_driver' => DB::table('vehicles')->where('user_id', $user->id)->whereNull('archived_at')->exists(),
            'is_moderator' => (bool) $user->is_moderator, 'is_admin' => (bool) $user->is_admin,
            'deletion_requested' => $user->deletion_requested_at !== null,
        ]]);
    }

    public function name(Request $request): JsonResponse
    {
        $request->user()->update($request->validate(['name' => ['required', 'string', 'between:2,80']]));

        return $this->me($request);
    }

    public function places(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'id' => ['nullable', 'integer', 'min:1']]);
        $query = DB::table('places');
        if (isset($data['id'])) {
            $query->where('id', $data['id']);
        }
        if (isset($data['q'])) {
            $search = str_replace('ё', 'е', mb_strtolower($data['q']));
            $needle = trim((string) preg_replace('/[^\p{L}\d -]+/u', ' ', $search));
            $query->where(fn ($lookup) => $lookup->where('search_name', 'like', $needle.'%')->orWhere('aliases', 'like', '%'.$needle.'%'))
                ->orderByRaw('CASE WHEN search_name = ? THEN 0 WHEN search_name LIKE ? THEN 1 ELSE 2 END', [$needle, $needle.'%']);
        }
        $places = $query->orderByDesc('population')->orderBy('id')->limit(10)->get()->map(TripView::place(...));

        return response()->json(['data' => $places]);
    }

    public function notices(Request $request): JsonResponse
    {
        $rows = DB::table('ride_notices')->where('user_id', $request->user()->id)->orderByDesc('id')->limit(60)
            ->get(['id', 'body', 'booking_id', 'read_at', 'created_at']);

        return response()->json(['data' => $rows]);
    }

    public function readNotice(Request $request, int $notice): Response
    {
        $record = DB::table('ride_notices')->where('id', $notice)->where('user_id', $request->user()->id);
        abort_if(! $record->exists(), 404, 'Уведомление не найдено.');
        $record->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function export(Request $request): JsonResponse
    {
        $user = $request->user()->id;
        $data = [
            'profile' => $this->me($request)->getData(true)['data'],
            'vehicles' => DB::table('vehicles')->where('user_id', $user)->get(),
            'trips' => DB::table('trips')->where('driver_id', $user)->get(),
            'stops' => DB::table('trip_stops')->whereIn('trip_id', DB::table('trips')->select('id')->where('driver_id', $user))->get(),
            'bookings' => DB::table('bookings')->where('passenger_id', $user)->get(),
            'messages' => DB::table('booking_messages')->where('author_id', $user)->get(),
            'reviews' => DB::table('ride_reviews')->where('author_id', $user)->get(),
        ];

        return response()->json($data)->header('Content-Disposition', 'attachment; filename="poputi-data.json"');
    }

    public function requestDeletion(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user()->id;
        DB::transaction(function () use ($user): void {
            $account = DB::table('users')->where('id', $user)->lockForUpdate()->first();
            if (! $account->deletion_requested_at) {
                DB::table('users')->where('id', $user)->update(['deletion_requested_at' => now()]);
                DB::table('ride_reports')->insert([
                    'reporter_id' => $user, 'target_type' => 'user', 'target_id' => $user,
                    'body' => 'Пользователь запросил удаление аккаунта и связанных персональных данных.', 'created_at' => now(),
                ]);
            }
        });

        return response()->json(['message' => 'Запрос на удаление передан на обработку.']);
    }
}
