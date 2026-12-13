<?php

namespace App\Http\Controllers;

use App\Jobs\SendModeratorInvitation;
use App\Models\User;
use App\Rides\BookingFlow;
use App\Rides\BookingView;
use App\Rides\TripView;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ModerationController
{
    public function report(Request $request, BookingFlow $flow): JsonResponse
    {
        $input = $request->validate([
            'target_type' => ['required', Rule::in(['trip', 'booking', 'review'])],
            'target_id' => ['required', 'integer', 'min:1'],
            'body' => ['required', 'string', 'between:10,1500'],
        ]);
        $user = $request->user()->id;
        $target = (int) $input['target_id'];
        match ($input['target_type']) {
            'trip' => abort_unless(TripView::public(TripView::query())->where('trips.id', $target)->exists(), 404, 'Поездка не найдена.'),
            'booking' => $flow->participants($target, $user),
            'review' => abort_unless(DB::table('ride_reviews')->where('id', $target)->whereNull('hidden_at')->exists(), 404, 'Отзыв не найден.'),
            default => abort(422, 'Выберите объект обращения.'),
        };
        abort_if(DB::table('ride_reports')->where('reporter_id', $user)->where('target_type', $input['target_type'])
            ->where('target_id', $target)->where('status', 'open')->exists(), 409, 'Обращение уже рассматривается.');
        $id = DB::table('ride_reports')->insertGetId($input + ['reporter_id' => $user, 'created_at' => now()]);

        return response()->json(['data' => ['id' => (int) $id]], 201);
    }

    public function reports(): JsonResponse
    {
        $page = DB::table('ride_reports')->leftJoin('users', 'users.id', '=', 'ride_reports.reporter_id')->select('ride_reports.*', 'users.name as reporter_name')
            ->orderByRaw("case when status = 'open' then 0 else 1 end")->orderByDesc('ride_reports.id')->paginate(30);
        $data = collect($page->items())->map(fn ($row) => [
            'id' => (int) $row->id, 'body' => $row->body, 'status' => $row->status, 'target_type' => $row->target_type,
            'target_id' => (int) $row->target_id, 'created_at' => TripView::date($row->created_at),
            'reporter' => ['id' => (int) $row->reporter_id, 'name' => $row->reporter_name ?? 'Система'],
        ]);

        return response()->json(['data' => $data, 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function inspect(Request $request, int $report, BookingView $view): JsonResponse
    {
        $item = DB::table('ride_reports')->where('id', $report)->first();
        abort_if(! $item, 404, 'Обращение не найдено.');
        $record = $item->target_type === 'booking' ? DB::table('bookings')->where('id', $item->target_id)->first() : null;
        $this->audit($request->user()->id, $report, 'inspect', 'Просмотр материалов обращения');

        return response()->json(['data' => [
            'booking' => $record ? $view->one((int) $record->id, (int) $record->passenger_id) : null,
            'messages' => $record ? DB::table('booking_messages')->where('booking_id', $record->id)->orderByDesc('id')->limit(50)->get(['body', 'created_at']) : [],
        ]]);
    }

    public function resolve(Request $request, int $report): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['dismiss', 'resolve', 'hide_trip', 'hide_review', 'suspend_account', 'erase_account'])],
            'reason' => ['required', 'string', 'between:5,500'],
        ]);
        $moderator = $request->user()->id;
        DB::transaction(function () use ($input, $moderator, $report): void {
            $item = DB::table('ride_reports')->where('id', $report)->lockForUpdate()->first();
            abort_if(! $item, 404, 'Обращение не найдено.');
            abort_if($item->status !== 'open', 409, 'Решение по обращению уже принято.');
            $action = $input['action'];
            match ($action) {
                'hide_trip' => $this->hide($item, 'trip', 'trips'),
                'hide_review' => $this->hide($item, 'review', 'ride_reviews'),
                'suspend_account' => $this->suspend($item, $moderator),
                'erase_account' => $this->erase($item, $moderator),
                default => null,
            };
            $this->audit($moderator, $report, $action, $input['reason']);
            DB::table('ride_reports')->where('id', $report)->update(['status' => $action === 'dismiss' ? 'dismissed' : 'resolved']);
        });

        return response()->json(['message' => 'Решение сохранено.']);
    }

    public function fuelRates(): JsonResponse
    {
        return response()->json(['data' => DB::table('fuel_rates')->orderByDesc('effective_at')->orderByDesc('id')->limit(30)->get()]);
    }

    public function createRate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fuel_type' => ['required', Rule::in(['petrol', 'diesel'])],
            'price_minor' => ['required', 'integer', 'between:1,100000'],
            'source' => ['required', 'string', 'between:5,500'],
            'effective_at' => ['nullable', 'date'],
        ]);
        $id = DB::transaction(function () use ($request, $data): int {
            $data['effective_at'] = isset($data['effective_at']) ? CarbonImmutable::parse($data['effective_at'])->utc() : now();
            $id = (int) DB::table('fuel_rates')->insertGetId($data);
            $this->audit($request->user()->id, null, 'fuel_rate', 'Добавлена запись справочника №'.$id);

            return $id;
        });

        return response()->json(['data' => DB::table('fuel_rates')->find($id)], 201);
    }

    public function moderatorAccounts(): JsonResponse
    {
        $accounts = User::query()->where('is_moderator', true)->orWhere('is_admin', true)
            ->orderByDesc('is_admin')->orderByDesc('id')->get()->map($this->moderatorAccount(...));

        return response()->json(['data' => $accounts]);
    }

    public function inviteModerator(Request $request): JsonResponse
    {
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => Str::lower($email)]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'between:2,80'],
            'email' => ['required', 'string', 'email:rfc', 'max:200'],
        ]);
        $admin = (int) $request->user()->id;

        try {
            $moderator = DB::transaction(function () use ($admin, $data): User {
                $account = new User($data + ['password' => Str::random(48)]);
                $account->forceFill(['is_moderator' => true, 'moderator_invited_at' => now()])->save();
                $this->audit($admin, null, 'invite_moderator', 'Приглашён модератор №'.$account->id);
                SendModeratorInvitation::dispatch($account->id)->afterCommit();

                return $account;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Аккаунт с таким адресом уже существует.']);
        }

        return response()->json(['data' => $this->moderatorAccount($moderator)], 201);
    }

    public function resendModeratorInvitation(Request $request, int $moderator): JsonResponse
    {
        $account = User::query()->whereKey($moderator)->where('is_moderator', true)->where('is_admin', false)->firstOrFail();
        abort_unless($account->moderator_invited_at && ! $account->hasVerifiedEmail() && ! $account->suspended_at, 409,
            'Повторное приглашение доступно для аккаунта, ожидающего подтверждения.');

        DB::transaction(function () use ($request, $account): void {
            $this->audit((int) $request->user()->id, null, 'resend_moderator_invitation', 'Повторно приглашён модератор №'.$account->id);
            SendModeratorInvitation::dispatch($account->id)->afterCommit();
        });

        return response()->json(['message' => 'Повторное приглашение поставлено в очередь.'], 202);
    }

    public function reviews(int $driver): JsonResponse
    {
        $rows = DB::table('ride_reviews')->join('users', 'users.id', '=', 'ride_reviews.author_id')
            ->where('recipient_id', $driver)->whereNull('hidden_at')->orderByDesc('ride_reviews.id')->limit(10)
            ->get(['ride_reviews.id', 'rating', 'body', 'ride_reviews.created_at', 'users.name']);

        return response()->json(['data' => $rows]);
    }

    /** @return array{id: int, name: string, email: string, is_admin: bool, status: 'invited'|'active'|'suspended'} */
    private function moderatorAccount(User $user): array
    {
        $status = match (true) {
            $user->suspended_at !== null => 'suspended',
            $user->hasVerifiedEmail() => 'active',
            default => 'invited',
        };

        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'is_admin' => (bool) $user->is_admin, 'status' => $status];
    }

    private function audit(int $moderator, ?int $report, string $action, string $reason): void
    {
        DB::table('moderation_events')->insert(['moderator_id' => $moderator, 'report_id' => $report, 'action' => $action, 'reason' => $reason, 'created_at' => now()]);
    }

    private function hide(object $report, string $type, string $table): void
    {
        abort_unless($report->target_type === $type, 422, 'Действие не подходит для объекта жалобы.');
        DB::table($table)->where('id', $report->target_id)->update(['hidden_at' => now()]);
    }

    private function suspend(object $report, int $moderator): void
    {
        $target = match ($report->target_type) {
            'trip' => DB::table('trips')->where('id', $report->target_id)->value('driver_id'),
            'review' => DB::table('ride_reviews')->where('id', $report->target_id)->value('author_id'),
            default => null,
        };
        abort_if(! $target || (int) $target === $moderator, 422, 'У этого обращения нет подходящего аккаунта для ограничения.');
        abort_unless(DB::table('users')->where('id', $target)->where('is_moderator', false)->where('is_admin', false)
            ->update(['suspended_at' => now()]), 422, 'Аккаунт команды модерации защищён.');
    }

    private function erase(object $report, int $moderator): void
    {
        abort_unless($report->target_type === 'user' && $report->reporter_id === $report->target_id, 422, 'Нужен запрос владельца аккаунта.');
        $id = (int) $report->target_id;
        $account = DB::table('users')->where('id', $id)->where('is_moderator', false)->where('is_admin', false)
            ->whereNotNull('deletion_requested_at')->lockForUpdate()->first();
        abort_if(! $account || $id === $moderator, 422, 'Аккаунт недоступен для этой операции.');
        $active = DB::table('trips')->where('driver_id', $id)->whereIn('status', ['published', 'in_progress'])->exists()
            || DB::table('bookings')->where('passenger_id', $id)->whereIn('status', ['requested', 'confirmed', 'boarded'])->exists();
        abort_if($active, 409, 'Сначала завершите активные поездки и брони.');
        DB::table('users')->where('id', $id)->update([
            'name' => 'Удалённый пользователь', 'email' => (string) Str::uuid().'@deleted.invalid',
            'password' => Hash::make(Str::random(50)), 'suspended_at' => now(), 'remember_token' => null,
            'payout_wallet' => null,
            'email_verified_at' => null, 'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
        ]);
        DB::table('sessions')->where('user_id', $id)->delete();
        DB::table('password_reset_tokens')->where('email', $account->email)->delete();
        DB::table('booking_messages')->where('author_id', $id)->update(['body' => 'Сообщение удалено по запросу автора.']);
        DB::table('ride_reviews')->where('author_id', $id)->update(['hidden_at' => now(), 'body' => 'Отзыв удалён по запросу автора.']);
        DB::table('ride_notices')->where('user_id', $id)->delete();
        // История сохраняет города, а точные места встречи заменяются публичными координатами.
        DB::table('trip_stops')->whereIn('trip_id', DB::table('trips')->select('id')->where('driver_id', $id))->update([
            'meeting_point' => 'Точка встречи удалена',
            'lat' => DB::table('places')->select('lat')->whereColumn('places.id', 'trip_stops.place_id'),
            'lng' => DB::table('places')->select('lng')->whereColumn('places.id', 'trip_stops.place_id'),
        ]);
        DB::table('trips')->where('driver_id', $id)->update(['notes' => '', 'geometry' => null]);
    }
}
