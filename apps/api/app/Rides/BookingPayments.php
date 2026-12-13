<?php

namespace App\Rides;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class BookingPayments
{
    private const CHECKOUT = ['creating', 'pending'];

    private const SETTLING = ['payout_pending', 'refund_pending'];

    private const NOT_DELIVERED = ['cancelled', 'interrupted', 'rejected', 'expired', 'no_show'];

    public function __construct(private YooKassa $gateway, private BookingFlow $bookings) {}

    public function summary(object $booking, int $viewer, ?string $pickup): array
    {
        $payment = self::latest((int) $booking->id);
        $driver = (int) $booking->driver_id === $viewer;
        $enabled = $this->gateway->enabled();
        $connected = $enabled && DB::table('users')->where('id', $booking->driver_id)
            ->whereNull('suspended_at')->whereNotNull('payout_wallet')->exists();
        $net = $connected ? $this->gateway->payoutMinor((int) $booking->amount_minor) : null;
        $open = self::canCheckOut($booking, $pickup);
        $activeCheckout = $payment && in_array($payment->status, self::CHECKOUT, true) && $this->gateway->matches($payment)
            && (! $payment->deal_expires_at || CarbonImmutable::parse($payment->deal_expires_at)->isFuture());
        $offerPayout = $net !== null && $net >= 100;
        $canPay = ! $driver && $open && ($activeCheckout || ((! $payment || $payment->status === 'canceled') && $offerPayout));

        return [
            'enabled' => $enabled,
            'status' => $payment->status ?? 'direct',
            'test' => $payment ? (bool) $payment->test : ($enabled && $this->gateway->testMode()),
            'can_pay' => $canPay,
            'can_refresh' => $payment !== null && $this->gateway->matches($payment)
                && ! in_array($payment->status, ['canceled', 'refunded', 'paid_out'], true),
            'can_retry_payout' => $driver && $connected && $payment?->status === 'payout_failed'
                && $this->gateway->matches($payment) && CarbonImmutable::parse($payment->deal_expires_at)->isFuture(),
            'checkout_url' => $canPay && $activeCheckout ? $payment->checkout_url : null,
            'payout_minor' => $driver ? ($payment ? (int) $payment->payout_minor : ($offerPayout ? $net : null)) : null,
        ];
    }

    public function start(int $bookingId, int $user): void
    {
        abort_unless($this->gateway->enabled(), 503, 'Онлайн-оплата временно недоступна.');
        $this->bookings->participants($bookingId, $user);
        $id = DB::transaction(function () use ($bookingId, $user): int {
            $booking = $this->lockBooking($bookingId);
            abort_unless((int) $booking->passenger_id === $user, 403, 'Оплату выполняет пассажир.');
            abort_unless(self::canCheckOut($booking, $booking->pickup_at), 409, 'Оплата доступна после подтверждения брони и до посадки.');
            $previous = self::latest($bookingId);
            if ($previous && $previous->status !== 'canceled') {
                abort_unless(in_array($previous->status, self::CHECKOUT, true) && $this->gateway->matches($previous), 409, 'По этой брони уже есть операция онлайн-оплаты.');

                return (int) $previous->id;
            }

            $payout = $this->gateway->payoutMinor((int) $booking->amount_minor);
            abort_unless($booking->payout_wallet && $booking->driver_suspended_at === null && $payout >= 100, 409, 'Онлайн-оплата недоступна для этой брони.');

            return (int) DB::table('booking_payments')->insertGetId([
                'booking_id' => $bookingId, 'reference' => (string) Str::uuid(),
                'shop_id' => $this->gateway->shopId(), 'test' => $this->gateway->testMode(),
                'amount_minor' => $booking->amount_minor, 'payout_minor' => $payout, 'payout_wallet' => $booking->payout_wallet,
                'return_url' => rtrim((string) config('app.url'), '/').'/bookings/'.$bookingId.'?payment=return',
                'status' => 'creating', 'next_check_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, attempts: 3);

        $this->reconcile($id);
        $payment = DB::table('booking_payments')->where('id', $id)->firstOrFail();
        abort_if($payment->status === 'canceled' && ! $payment->payment_started_at, 409, 'Оплата недоступна. Проверьте статус брони или попробуйте ближе к поездке.');
    }

    public function refresh(int $bookingId, int $user): void
    {
        $this->bookings->participants($bookingId, $user);
        $payment = self::latest($bookingId);
        abort_unless($payment, 404, 'Онлайн-платёж не найден.');
        abort_unless($this->gateway->matches($payment), 503, 'Проверка оплаты временно недоступна.');
        $this->reconcile((int) $payment->id);
    }

    public function retryPayout(int $bookingId, int $driver): void
    {
        $this->bookings->participants($bookingId, $driver);
        $id = DB::transaction(function () use ($bookingId, $driver): int {
            $booking = $this->lockBooking($bookingId);
            abort_unless((int) $booking->driver_id === $driver, 403, 'Повтор выплаты доступен водителю.');
            $payment = self::latest($bookingId);
            abort_unless($payment && $payment->status === 'payout_failed' && $this->gateway->matches($payment)
                && self::fulfilled($booking) && $booking->payout_wallet
                && CarbonImmutable::parse($payment->deal_expires_at)->isFuture(), 409, 'Сейчас выплата недоступна. Проверьте кошелёк и статус сделки.');
            $this->reserveOperation($payment, 'payout', $booking->payout_wallet);

            return (int) $payment->id;
        }, attempts: 3);
        $this->reconcile($id);
    }

    public static function awaitingPayment(int $bookingId): bool
    {
        return in_array(self::latest($bookingId)?->status, ['creating', 'pending', 'review'], true);
    }

    public function reconcileDue(int $limit = 20): void
    {
        if (! $this->gateway->enabled()) {
            return;
        }

        $ids = DB::table('booking_payments as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')
            ->join('trips as t', 't.id', '=', 'b.trip_id')
            ->where('p.shop_id', $this->gateway->shopId())->where('p.test', $this->gateway->testMode())
            ->where('p.next_check_at', '<=', now())
            ->where(function ($due): void {
                $due->whereIn('p.status', [...self::CHECKOUT, ...self::SETTLING])
                    ->orWhere(fn ($settle) => $settle->where('p.status', 'paid')->where(fn ($result) => $result
                        ->whereIn('b.status', self::NOT_DELIVERED)
                        ->orWhere(fn ($delivered) => $delivered->where('b.status', 'completed')->whereIn('t.status', ['completed', 'interrupted']))))
                    ->orWhere(fn ($expired) => $expired->whereIn('p.status', ['paid', 'payout_failed', 'refund_failed', 'settlement_review'])
                        ->where('p.deal_expires_at', '<=', now()));
            })->orderBy('p.next_check_at')->orderBy('p.id')->limit($limit)->pluck('p.id');
        foreach ($ids as $id) {
            DB::table('booking_payments')->where('id', $id)->update(['next_check_at' => now()->addMinute()]);
            try {
                $this->reconcile((int) $id);
            } catch (HttpExceptionInterface $error) {
                Log::warning('Не удалось сверить платёж брони с ЮKassa.', ['payment' => $id, 'status' => $error->getStatusCode()]);
            }
        }
    }

    /**
     * Уведомление только указывает на объект. Суммы и итог читаются из API магазина.
     */
    public function notification(string $event, array $object): void
    {
        if (! $this->gateway->enabled() || ! YooKassa::isId($object['id'] ?? null)) {
            return;
        }
        $id = $object['id'];
        if (in_array($event, ['payment.succeeded', 'payment.canceled'], true)) {
            $payment = $this->findByProvider('payment_id', $id, data_get($object, 'metadata.poputi_payment'));
            if ($payment) {
                $this->applyPayment($payment, $this->gateway->payment($id), $id);
            }

            return;
        }
        if ($event === 'deal.closed') {
            $payment = $this->findByProvider('deal_id', $id);
            if ($payment && $payment->payment_id) {
                $this->applyPayment($payment, $this->gateway->payment($payment->payment_id), $payment->payment_id);
            }

            return;
        }
        $kind = match ($event) {
            'refund.succeeded' => 'refund',
            'payout.succeeded', 'payout.canceled' => 'payout',
            default => null,
        };
        if (! $kind) {
            return;
        }
        $operation = DB::table('booking_payment_operations')->where('kind', $kind)->where('provider_id', $id)->first();
        $reference = data_get($object, 'metadata.poputi_operation');
        if (! $operation && $kind === 'payout' && is_string($reference) && Str::isUuid($reference)) {
            $operation = DB::table('booking_payment_operations')->where('kind', $kind)->where('reference', $reference)->whereNull('provider_id')->first();
        }
        if ($operation) {
            $payment = DB::table('booking_payments')->where('id', $operation->booking_payment_id)->first();
            if ($payment && $this->gateway->matches($payment)) {
                $this->applyOperation($payment, $operation, $this->gateway->operation($kind, $id), $id);
            }
        } elseif ($kind === 'refund' && YooKassa::isId($object['payment_id'] ?? null)) {
            $payment = $this->findByProvider('payment_id', $object['payment_id']);
            if ($payment) {
                $operation = $this->operationFor($payment);
                if ($operation?->kind === 'refund' && ! $operation->provider_id) {
                    $this->applyOperation($payment, $operation, $this->gateway->operation('refund', $id), $id);
                } elseif ($operation === null || $payment->status === 'refund_failed') {
                    $this->applyPayment($payment, $this->gateway->payment($payment->payment_id), $payment->payment_id);
                }
            }
        }
    }

    private function reconcile(int $id): void
    {
        $payment = DB::table('booking_payments')->where('id', $id)->first();
        if (! $payment || ! $this->gateway->matches($payment)) {
            return;
        }
        if ($payment->status === 'creating') {
            $this->advanceCheckout($payment);
        } elseif (in_array($payment->status, ['pending', 'review'], true) && $payment->payment_id) {
            $this->applyPayment($payment, $this->gateway->payment($payment->payment_id), $payment->payment_id);
        }

        $payment = DB::table('booking_payments')->where('id', $id)->firstOrFail();
        $expired = $payment->deal_expires_at && ! CarbonImmutable::parse($payment->deal_expires_at)->isFuture();
        if ($expired && $payment->payment_id && in_array($payment->status, ['paid', 'payout_failed', 'refund_failed', 'settlement_review', ...self::SETTLING], true)) {
            $this->applyPayment($payment, $this->gateway->payment($payment->payment_id), $payment->payment_id);
        }
        $operation = DB::transaction(function () use ($payment, $expired): ?stdClass {
            $booking = $this->lockBooking((int) $payment->booking_id);
            $current = DB::table('booking_payments')->where('id', $payment->id)->firstOrFail();
            if (in_array($current->status, self::SETTLING, true)) {
                return $this->operationFor($current);
            }
            if ($current->status !== 'paid' || $expired) {
                return null;
            }
            if (in_array($booking->status, self::NOT_DELIVERED, true)) {
                return $this->reserveOperation($current, 'refund');
            }

            return self::fulfilled($booking) ? $this->reserveOperation($current, 'payout', $current->payout_wallet) : null;
        }, attempts: 3);
        if ($operation?->provider_id) {
            $this->applyOperation($payment, $operation, $this->gateway->operation($operation->kind, $operation->provider_id), $operation->provider_id);
        } elseif ($operation && $operation->status === 'creating') {
            if (! $expired && self::canReplay($operation->created_at)) {
                $this->applyOperation($payment, $operation, $this->gateway->createOperation($payment, $operation));
            } else {
                $this->markForReview($payment, $operation);
            }
        }
    }

    private function advanceCheckout(object $payment): void
    {
        if (! $payment->deal_id) {
            if (! self::canReplay($payment->created_at)) {
                $this->markForReview($payment);

                return;
            }
            $deal = $this->gateway->openDeal($payment);
            abort_unless(YooKassa::isId($deal['id'] ?? null) && ($deal['status'] ?? null) === 'opened'
                && YooKassa::responseMatchesMode($deal, (bool) $payment->test) && is_string($deal['expires_at'] ?? null)
                && data_get($deal, 'metadata.poputi_payment') === $payment->reference, 502, 'ЮKassa вернула данные другой сделки.');
            DB::table('booking_payments')->where('id', $payment->id)->where('status', 'creating')->whereNull('deal_id')
                ->update(['deal_id' => $deal['id'], 'deal_expires_at' => CarbonImmutable::parse($deal['expires_at']), 'updated_at' => now()]);
        }
        /** После сетевого запроса повторно проверяем заявку под той же блокировкой, что и при отмене. */
        $current = DB::transaction(function () use ($payment): ?stdClass {
            $booking = $this->lockBooking((int) $payment->booking_id);
            $record = DB::table('booking_payments')->where('id', $payment->id)->firstOrFail();
            if ($record->status !== 'creating') {
                return null;
            }
            if (! $record->payment_started_at) {
                if (! $booking->ends_at || $booking->driver_suspended_at !== null || ! self::canCheckOut($booking, $booking->pickup_at)
                    || CarbonImmutable::parse($record->deal_expires_at)->lessThanOrEqualTo(CarbonImmutable::parse($booking->ends_at)->addHours(2))) {
                    $this->updatePayment($record, 'canceled', ['payout_wallet' => null]);

                    return null;
                }
                $record->payment_started_at = now()->toDateTimeString();
                DB::table('booking_payments')->where('id', $record->id)->update(['payment_started_at' => $record->payment_started_at]);
            }

            return $record;
        }, attempts: 3);
        if (! $current) {
            return;
        }
        if (! CarbonImmutable::parse($current->deal_expires_at)->isFuture() || ! self::canReplay($current->payment_started_at)) {
            $this->markForReview($current);

            return;
        }
        $this->applyPayment($current, $this->gateway->createPayment($current));
    }

    private function applyPayment(object $payment, array $response, ?string $requestedId = null): void
    {
        $id = $response['id'] ?? null;
        $remote = $response['status'] ?? null;
        abort_unless(YooKassa::isId($id) && ($requestedId === null || $id === $requestedId)
            && data_get($response, 'metadata.poputi_payment') === $payment->reference
            && data_get($response, 'deal.id') === $payment->deal_id
            && YooKassa::responseMatchesMode($response, (bool) $payment->test)
            && self::matchesAmount($response['amount'] ?? null, (int) $payment->amount_minor)
            && in_array($remote, ['pending', 'waiting_for_capture', 'succeeded', 'canceled'], true), 502, 'Сумму или принадлежность платежа не удалось подтвердить.');
        $url = YooKassa::checkoutUrl(data_get($response, 'confirmation.confirmation_url'));
        $fullRefund = self::matchesAmount($response['refunded_amount'] ?? null, (int) $payment->amount_minor);

        DB::transaction(function () use ($payment, $id, $remote, $url, $fullRefund): void {
            $this->lockBooking((int) $payment->booking_id);
            $record = DB::table('booking_payments')->where('id', $payment->id)->firstOrFail();
            abort_if($record->payment_id && $record->payment_id !== $id, 502, 'Идентификатор платежа отличается.');
            if ($fullRefund && ! in_array($record->status, ['canceled', 'paid_out', 'refunded'], true)) {
                $this->updatePayment($record, 'refunded', ['payment_id' => $id, 'payout_wallet' => null, 'checkout_url' => null]);

                return;
            }
            if (! in_array($record->status, ['creating', 'pending', 'review'], true)) {
                return;
            }
            $status = match ($remote) {
                'succeeded' => 'paid',
                'canceled' => 'canceled',
                default => 'pending',
            };
            $this->updatePayment($record, $status, [
                'payment_id' => $id,
                'checkout_url' => $status === 'pending' ? ($url ?? $record->checkout_url) : null,
                'payout_wallet' => $status === 'canceled' ? null : $record->payout_wallet,
            ]);
        }, attempts: 3);
    }

    private function reserveOperation(object $payment, string $kind, ?string $wallet = null): stdClass
    {
        $id = DB::table('booking_payment_operations')->insertGetId([
            'booking_payment_id' => $payment->id, 'reference' => (string) Str::uuid(),
            'kind' => $kind, 'status' => 'creating', 'payout_wallet' => $wallet, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->updatePayment($payment, $kind.'_pending');

        return DB::table('booking_payment_operations')->where('id', $id)->firstOrFail();
    }

    private function applyOperation(object $payment, object $operation, array $response, ?string $requestedId = null): void
    {
        $id = $response['id'] ?? null;
        $status = $response['status'] ?? null;
        $refund = $operation->kind === 'refund';
        $same = $refund ? ($response['payment_id'] ?? null) === $payment->payment_id :
            data_get($response, 'deal.id') === $payment->deal_id && YooKassa::responseMatchesMode($response, (bool) $payment->test)
            && data_get($response, 'metadata.poputi_operation') === $operation->reference;
        $amount = $refund ? (int) $payment->amount_minor : (int) $payment->payout_minor;
        abort_unless($same && YooKassa::isId($id) && ($requestedId === null || $id === $requestedId)
            && self::matchesAmount($response['amount'] ?? null, $amount)
            && in_array($status, ['pending', 'succeeded', 'canceled'], true), 502, 'Сумму или принадлежность операции не удалось подтвердить.');
        DB::transaction(function () use ($payment, $operation, $id, $status, $refund): void {
            $this->lockBooking((int) $payment->booking_id);
            $record = DB::table('booking_payment_operations')->where('id', $operation->id)->firstOrFail();
            abort_if($record->provider_id && $record->provider_id !== $id, 502, 'Идентификатор операции отличается.');
            if (in_array($record->status, ['succeeded', 'canceled'], true)) {
                return;
            }
            DB::table('booking_payment_operations')->where('id', $record->id)->update([
                'provider_id' => $id, 'status' => $status,
                'payout_wallet' => $status === 'pending' ? $record->payout_wallet : null, 'updated_at' => now(),
            ]);
            $current = DB::table('booking_payments')->where('id', $payment->id)->firstOrFail();
            if ($this->operationFor($current)?->id !== $record->id || in_array($current->status, ['paid_out', 'refunded'], true)) {
                return;
            }
            $state = match ($status) {
                'succeeded' => $refund ? 'refunded' : 'paid_out',
                'canceled' => $record->kind.'_failed',
                default => $record->kind.'_pending',
            };
            $this->updatePayment($current, $state, $status === 'pending' ? [] : ['payout_wallet' => null]);
        }, attempts: 3);
    }

    private function markForReview(object $payment, ?object $operation = null): void
    {
        DB::transaction(function () use ($payment, $operation): void {
            $this->lockBooking((int) $payment->booking_id);
            $record = DB::table('booking_payments')->where('id', $payment->id)->firstOrFail();
            if ($operation) {
                $changed = DB::table('booking_payment_operations')->where('id', $operation->id)->whereNull('provider_id')
                    ->where('status', 'creating')->update(['status' => 'review', 'updated_at' => now()]);
                if ($changed && in_array($record->status, self::SETTLING, true)) {
                    $this->updatePayment($record, 'settlement_review');
                }
            } elseif ($record->status === 'creating' && ! $record->payment_id) {
                $this->updatePayment($record, 'review');
            }
        }, attempts: 3);
    }

    private function lockBooking(int $id): stdClass
    {
        $trip = DB::table('bookings')->where('id', $id)->value('trip_id');
        abort_if($trip === null, 404, 'Заявка не найдена.');
        DB::table('trips')->where('id', $trip)->lockForUpdate()->first();

        return DB::table('bookings as b')->join('trips as t', 't.id', '=', 'b.trip_id')
            ->join('users as d', 'd.id', '=', 't.driver_id')->join('trip_stops as s', 's.id', '=', 'b.from_stop_id')
            ->where('b.id', $id)->select('b.*', 't.driver_id', 't.status as trip_status', 't.ends_at',
                't.hidden_at', 'd.payout_wallet', 'd.suspended_at as driver_suspended_at', 's.planned_at as pickup_at')->first();
    }

    private static function latest(int $booking): ?stdClass
    {
        return DB::table('booking_payments')->where('booking_id', $booking)->orderByDesc('id')->first();
    }

    private function operationFor(object $payment): ?stdClass
    {
        return DB::table('booking_payment_operations')->where('booking_payment_id', $payment->id)->orderByDesc('id')->first();
    }

    private function findByProvider(string $field, string $id, mixed $reference = null): ?stdClass
    {
        $query = DB::table('booking_payments')->where('shop_id', $this->gateway->shopId())->where('test', $this->gateway->testMode());
        $payment = (clone $query)->where($field, $id)->first();
        if (! $payment && is_string($reference) && Str::isUuid($reference)) {
            return $query->where('reference', $reference)->whereNull($field)->whereNotNull('payment_started_at')->first();
        }

        return $payment;
    }

    private function updatePayment(object $payment, string $status, array $attributes = []): void
    {
        DB::table('booking_payments')->where('id', $payment->id)->update($attributes + [
            'status' => $status, 'next_check_at' => now()->addMinute(), 'updated_at' => now(),
        ]);
    }

    private static function canReplay(string $createdAt): bool
    {
        return CarbonImmutable::parse($createdAt)->greaterThan(now()->subHours(23));
    }

    private static function canCheckOut(object $booking, ?string $pickup): bool
    {
        return $booking->status === 'confirmed' && $booking->currency === 'RUB' && $booking->hidden_at === null
            && in_array($booking->trip_status, ['published', 'in_progress'], true) && $pickup
            && CarbonImmutable::parse($pickup)->isFuture();
    }

    private static function fulfilled(object $booking): bool
    {
        return $booking->status === 'completed' && in_array($booking->trip_status, ['completed', 'interrupted'], true);
    }

    private static function matchesAmount(mixed $received, int $minor): bool
    {
        $expected = YooKassa::amount($minor);

        return is_array($received) && ($received['currency'] ?? null) === $expected['currency'] && ($received['value'] ?? null) === $expected['value'];
    }
}
