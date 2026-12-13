<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rides\BookingFlow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\RideScenario;
use Tests\TestCase;

final class BookingPaymentTest extends TestCase
{
    use RefreshDatabase, RideScenario;

    private const API = 'https://api.yookassa.ru/v3';

    private const WALLET = '410011000002222';

    private const CHECKOUT = 'https://yoomoney.ru/checkout/example-only';

    private array $payment = [];

    private array $payout = [];

    private array $refund = [];

    private string $nextPayoutStatus = 'pending';

    private bool $losePayoutResponse = false;

    private int $dealLifeHours = 240;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-12T10:00:00Z'));
        config()->set('app.url', 'http://localhost:18080');
        config()->set('services.yookassa', ['enabled' => true, 'shop_id' => 'fake-test', 'secret_key' => 'fixture-only', 'test' => true, 'platform_fee_bps' => 800]);
        Http::preventStrayRequests();
        Http::fake([self::API.'/*' => fn (Request $request) => $this->gateway($request)]);
    }

    public function test_only_passenger_starts_a_single_checkout_with_the_fixed_booking_price(): void
    {
        [$id, , $driver, $passenger] = $this->booking();
        $path = $this->path($id);
        $this->actingAs(User::factory()->create())->postJson($path)->assertNotFound();
        $this->actingAs($driver)->postJson($path)->assertForbidden();
        $this->actingAs($passenger)->postJson($path, ['amount' => 1])->assertOk()
            ->assertJsonPath('data.payment.status', 'pending')->assertJsonPath('data.payment.checkout_url', self::CHECKOUT)
            ->assertJsonPath('data.payment.payout_minor', null);
        $this->postJson($path)->assertOk()->assertJsonPath('data.payment.checkout_url', self::CHECKOUT);

        $this->assertDatabaseCount('booking_payments', 1);
        $stored = DB::table('booking_payments')->first();
        $this->assertNotSame(self::WALLET, $stored->payout_wallet);
        $this->assertSame(self::WALLET, Crypt::decryptString($stored->payout_wallet));
        $this->assertSame(1, $this->posts('deals')->count());
        $this->assertSame(1, $this->posts('payments')->count());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === self::API.'/payments'
            && $request['amount'] === ['value' => '390.00', 'currency' => 'RUB']
            && $request['deal']['settlements'][0]['amount']['value'] === '358.80'
            && $request['confirmation']['return_url'] === 'http://localhost:18080/bookings/'.$id.'?payment=return'
            && $request->hasHeader('Idempotence-Key', 'payment-'.$stored->reference));
    }

    public function test_insufficient_deal_lifetime_prevents_attempting_a_charge(): void
    {
        $this->dealLifeHours = 1;
        [$id, , , $passenger] = $this->booking();
        $this->actingAs($passenger)->postJson($this->path($id))->assertConflict();
        $this->assertDatabaseHas('booking_payments', ['booking_id' => $id, 'status' => 'canceled', 'payment_started_at' => null]);
        $this->assertSame(0, $this->posts('payments')->count());
    }

    public function test_confirmed_funds_are_released_once_and_only_after_trip_completion(): void
    {
        [$id, $trip, $driver, $passenger] = $this->booking();
        $this->actingAs($passenger)->postJson($this->path($id))->assertOk();
        $this->travelTo(CarbonImmutable::parse($trip['stops'][0]->planned_at)->addMinute());
        app(BookingFlow::class)->changeTrip($trip['id'], $driver->id, 'start', null);
        $this->actingAs($driver)->postJson('/api/v1/bookings/'.$id.'/transition', ['action' => 'board'])->assertConflict();
        $this->payment['status'] = 'succeeded';
        $this->notify('payment.succeeded', ['id' => $this->payment['id']])->assertOk();
        $this->getJson('/api/v1/bookings/'.$id)->assertJsonPath('data.payment.status', 'paid')->assertJsonPath('data.payment.payout_minor', 35880);
        app(BookingFlow::class)->changeBooking($id, $driver->id, 'board');
        app(BookingFlow::class)->changeBooking($id, $driver->id, 'arrive');
        $this->travel(2)->minutes();
        $this->artisan('rides:payments-reconcile')->assertSuccessful();
        $this->assertSame(0, $this->posts('payouts')->count());

        app(BookingFlow::class)->changeTrip($trip['id'], $driver->id, 'finish', null);
        $this->artisan('rides:payments-reconcile')->assertSuccessful();
        $this->assertDatabaseHas('booking_payments', ['booking_id' => $id, 'status' => 'payout_pending']);
        $payoutRequest = $this->posts('payouts')->first()[0];
        $this->assertSame(self::WALLET, $payoutRequest['payout_destination_data']['account_number']);
        $this->assertSame('358.80', $payoutRequest['amount']['value']);
        $this->payout['status'] = 'succeeded';
        $this->notify('payout.succeeded', ['id' => $this->payout['id']])->assertOk();
        $this->notify('payout.succeeded', ['id' => $this->payout['id']])->assertOk();
        $this->getJson('/api/v1/bookings/'.$id)->assertJsonPath('data.payment.status', 'paid_out');
        $this->assertDatabaseHas('booking_payments', ['booking_id' => $id, 'payout_wallet' => null]);
        $this->assertSame(1, $this->posts('payouts')->count());
    }

    public function test_late_payment_after_cancellation_is_fully_refunded(): void
    {
        [$id, , , $passenger] = $this->booking();
        $this->actingAs($passenger)->postJson($this->path($id))->assertOk();
        $this->postJson('/api/v1/bookings/'.$id.'/transition', ['action' => 'cancel'])->assertOk();
        $this->payment['status'] = 'succeeded';
        $this->notify('payment.succeeded', ['id' => $this->payment['id']])->assertOk();
        $this->travel(2)->minutes();
        $this->artisan('rides:payments-reconcile')->assertSuccessful();
        $this->getJson('/api/v1/bookings/'.$id)->assertJsonPath('data.payment.status', 'refund_pending');
        $this->assertSame('390.00', $this->posts('refunds')->first()[0]['amount']['value']);
        $this->assertSame(0, $this->posts('payouts')->count());
        $this->refund['status'] = 'succeeded';
        $this->notify('refund.succeeded', ['id' => $this->refund['id']])->assertOk();
        $this->getJson('/api/v1/bookings/'.$id)->assertJsonPath('data.payment.status', 'refunded');
    }

    public function test_webhook_content_and_redirect_cannot_confirm_mismatched_funds(): void
    {
        [$id, , , $passenger] = $this->booking();
        $this->actingAs($passenger)->postJson($this->path($id))->assertOk();
        $object = $this->payment;
        $object['status'] = 'succeeded';
        $this->notify('payment.succeeded', $object)->assertOk();
        $this->getJson('/api/v1/bookings/'.$id)->assertJsonPath('data.payment.status', 'pending');
        $this->payment['status'] = 'succeeded';
        $this->payment['amount']['value'] = '5.00';
        $this->postJson($this->path($id).'/refresh')->assertStatus(502);
        $this->getJson('/api/v1/bookings/'.$id)->assertJsonPath('data.payment.status', 'pending');
    }

    public function test_expired_idempotency_window_stops_an_ambiguous_payout_from_being_posted_again(): void
    {
        [$id, $trip, $driver, $passenger] = $this->booking();
        $this->finishPaidRide($id, $trip, $driver, $passenger);
        $this->losePayoutResponse = true;
        $this->artisan('rides:payments-reconcile')->assertSuccessful();
        $this->assertSame(1, $this->posts('payouts')->count());
        $this->travel(25)->hours();
        $this->artisan('rides:payments-reconcile')->assertSuccessful();
        $this->actingAs($driver)->postJson($this->path($id).'/refresh')->assertOk()->assertJsonPath('data.payment.status', 'settlement_review');
        $this->assertSame(1, $this->posts('payouts')->count());
    }

    public function test_provider_rejection_allows_the_driver_to_retry_to_a_confirmed_new_wallet(): void
    {
        [$id, $trip, $driver, $passenger] = $this->booking();
        $this->finishPaidRide($id, $trip, $driver, $passenger);
        $this->nextPayoutStatus = 'canceled';
        $this->artisan('rides:payments-reconcile')->assertSuccessful();
        $this->actingAs($passenger)->postJson($this->path($id).'/retry-payout')->assertForbidden();
        $replacement = '410011000003333';
        $this->actingAs($driver)->patchJson('/api/v1/me/payout-details', ['wallet' => $replacement, 'password' => 'wrong'])->assertUnprocessable();
        $this->patchJson('/api/v1/me/payout-details', ['wallet' => $replacement, 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.wallet_last_four', '3333')->assertJsonMissingPath('data.wallet');
        $this->assertNotSame($replacement, $driver->fresh()->payout_wallet);
        $this->nextPayoutStatus = 'succeeded';
        $this->postJson($this->path($id).'/retry-payout')->assertOk()->assertJsonPath('data.payment.status', 'paid_out');
        [$first, $second] = $this->posts('payouts')->map(fn ($pair) => $pair[0])->all();
        $this->assertNotSame($first->header('Idempotence-Key'), $second->header('Idempotence-Key'));
        $this->assertSame($replacement, $second['payout_destination_data']['account_number']);
    }

    private function booking(): array
    {
        $driver = User::factory()->create(['payout_wallet' => Crypt::encryptString(self::WALLET)]);
        $passenger = User::factory()->create();
        $trip = $this->ride($driver);
        $flow = app(BookingFlow::class);
        $id = $flow->request($trip['id'], $passenger->id, $this->requestBody($trip), 'checkout-test');
        $flow->changeBooking($id, $driver->id, 'confirm');

        return [$id, $trip, $driver, $passenger];
    }

    private function finishPaidRide(int $id, array $trip, User $driver, User $passenger): void
    {
        $this->actingAs($passenger)->postJson($this->path($id))->assertOk();
        $this->payment['status'] = 'succeeded';
        $this->notify('payment.succeeded', ['id' => $this->payment['id']])->assertOk();
        $this->travelTo(CarbonImmutable::parse($trip['stops'][0]->planned_at)->addMinute());
        $flow = app(BookingFlow::class);
        $flow->changeTrip($trip['id'], $driver->id, 'start', null);
        $flow->changeBooking($id, $driver->id, 'board');
        $flow->changeBooking($id, $driver->id, 'arrive');
        $flow->changeTrip($trip['id'], $driver->id, 'finish', null);
    }

    private function notify(string $event, array $object)
    {
        return $this->postJson('/api/v1/webhooks/yookassa', ['type' => 'notification', 'event' => $event, 'object' => $object]);
    }

    private function path(int $id): string
    {
        return '/api/v1/bookings/'.$id.'/payment';
    }

    private function posts(string $resource)
    {
        return Http::recorded(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::API.'/'.$resource)
            ->values();
    }

    private function gateway(Request $request)
    {
        $path = substr($request->url(), strlen(self::API));
        if ($request->method() === 'POST') {
            return match ($path) {
                '/deals' => Http::response([
                    'id' => 'dl-test-escrow', 'status' => 'opened', 'test' => true, 'metadata' => $request['metadata'],
                    'expires_at' => now()->addHours($this->dealLifeHours)->toIso8601String(),
                ]),
                '/payments' => Http::response($this->payment = [
                    'id' => 'test-payment', 'status' => 'pending', 'test' => true, 'amount' => $request['amount'],
                    'deal' => $request['deal'], 'metadata' => $request['metadata'], 'confirmation' => ['confirmation_url' => self::CHECKOUT],
                ]),
                '/payouts' => $this->losePayoutResponse ? Http::response([], 500) : Http::response($this->payout = [
                    'id' => 'test-payout-'.$this->nextPayoutStatus, 'status' => $this->nextPayoutStatus, 'test' => 'true',
                    'deal' => $request['deal'], 'amount' => $request['amount'], 'metadata' => $request['metadata'],
                ]),
                '/refunds' => Http::response($this->refund = [
                    'id' => 'test-refund', 'status' => 'pending', 'amount' => $request['amount'], 'payment_id' => $request['payment_id'],
                ]),
                default => $this->fail('Unexpected POST '.$path),
            };
        }

        return match ($path) {
            '/payments/test-payment' => Http::response($this->payment),
            '/payouts/'.($this->payout['id'] ?? '') => Http::response($this->payout),
            '/refunds/test-refund' => Http::response($this->refund),
            default => $this->fail('Unexpected GET '.$path),
        };
    }
}
