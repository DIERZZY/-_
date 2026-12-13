<?php

namespace Tests\Feature;

use App\Jobs\DeliverRideNotice;
use App\Models\User;
use App\Rides\BookingFlow;
use App\Rides\OsrmPlanner;
use App\Rides\RoutePlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RideScenario;
use Tests\TestCase;

final class RideFlowTest extends TestCase
{
    use RefreshDatabase, RideScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->parse('2026-12-12T10:00:00Z'));
    }

    public function test_direction_pickup_day_price_and_public_privacy(): void
    {
        $driver = User::factory()->create();
        $trip = $this->ride($driver, departure: '2026-12-12T23:30');
        [$origin, $middle, $end] = $trip['stops']->all();
        $path = '/api/v1/trips?from_id='.$middle->place_id.'&to_id='.$end->place_id.'&date=2026-12-13&sort=price';
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.segment.price_minor', 26000)->assertJsonMissingPath('data.0.stops.0.meeting_point')
            ->assertJsonMissingPath('data.0.geometry');
        $this->getJson(str_replace('2026-12-13', '2026-12-12', $path))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/trips?from_id='.$end->place_id.'&to_id='.$origin->place_id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_driver_can_enter_and_reuse_a_car_directly_in_a_trip_draft(): void
    {
        $template = $this->ride(User::factory()->create())['draft'];
        unset($template['vehicle_id']);
        $driver = User::factory()->create();
        $vehicle = ['make' => 'Своя марка', 'model' => 'Испытательная модель', 'color' => 'Синий',
            'seats' => 3, 'fuel_type' => 'petrol', 'consumption_ml' => 8000];
        $input = $template + ['vehicle' => $vehicle];

        $id = $this->actingAs($driver)->postJson('/api/v1/trips', $input)->assertCreated()
            ->assertJsonPath('data.vehicle.make', $vehicle['make'])->assertJsonPath('data.vehicle.model', $vehicle['model'])->json('data.id');
        $this->patchJson('/api/v1/trips/'.$id, $input + ['revision' => 1])->assertOk()->assertJsonPath('data.revision', 2);
        $invalid = array_replace($input, ['revision' => 2, 'offered_seats' => 4, 'vehicle' => array_replace($vehicle, ['make' => 'Не сохранится'])]);
        $this->patchJson('/api/v1/trips/'.$id, $invalid)->assertUnprocessable();
        $vehicleId = DB::table('vehicles')->where('user_id', $driver->id)->value('id');
        $this->postJson('/api/v1/trips', $template + ['vehicle_id' => $vehicleId, 'vehicle' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle');
        $this->assertSame(1, DB::table('vehicles')->where('user_id', $driver->id)->count());
        $this->assertDatabaseMissing('vehicles', ['user_id' => $driver->id, 'make' => 'Не сохранится']);
    }

    public function test_requests_are_idempotent_and_one_seat_can_be_used_on_adjacent_legs(): void
    {
        Queue::fake();
        $driver = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $third = User::factory()->create();
        $trip = $this->ride($driver, 1);
        $endpoint = '/api/v1/trips/'.$trip['id'].'/bookings';
        $body = $this->requestBody($trip, 0, 1);
        $firstId = $this->actingAs($first)->postJson($endpoint, $body, ['Idempotency-Key' => 'test-first-key'])->assertCreated()->json('data.id');
        $this->postJson($endpoint, $body, ['Idempotency-Key' => 'test-first-key'])->assertCreated()->assertJsonPath('data.id', $firstId);
        $this->postJson($endpoint, $body + [], ['Idempotency-Key' => 'different-key'])->assertConflict();
        $this->postJson($endpoint, $this->requestBody($trip, 0, 2), ['Idempotency-Key' => 'test-first-key'])->assertConflict();
        Queue::assertPushed(DeliverRideNotice::class, 1);

        $secondId = $this->actingAs($second)->postJson($endpoint, $this->requestBody($trip, 1, 2), ['Idempotency-Key' => 'second-test-key'])->assertCreated()->json('data.id');
        $thirdId = $this->actingAs($third)->postJson($endpoint, $this->requestBody($trip, 0, 2), ['Idempotency-Key' => 'third-test-key'])->assertCreated()->json('data.id');
        $this->actingAs($driver)->postJson('/api/v1/bookings/'.$firstId.'/transition', ['action' => 'confirm'])->assertOk();
        $this->postJson('/api/v1/bookings/'.$secondId.'/transition', ['action' => 'confirm'])->assertOk();
        $this->postJson('/api/v1/bookings/'.$thirdId.'/transition', ['action' => 'confirm'])->assertConflict();
        $this->actingAs($first)->postJson('/api/v1/bookings/'.$firstId.'/transition', ['action' => 'cancel'])->assertOk();
        $this->actingAs($driver)->postJson('/api/v1/bookings/'.$thirdId.'/transition', ['action' => 'confirm'])->assertConflict();
    }

    public function test_privacy_and_complete_trip_with_messages_and_reviews(): void
    {
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $other = User::factory()->create();
        $trip = $this->ride($driver);
        $id = $this->actingAs($passenger)->postJson('/api/v1/trips/'.$trip['id'].'/bookings', $this->requestBody($trip, 0, 2, 2), ['Idempotency-Key' => 'a-journey-test'])->assertCreated()
            ->assertJsonPath('data.amount_minor', 78000)->assertJsonMissingPath('data.from.meeting_point')->json('data.id');
        $url = '/api/v1/bookings/'.$id;
        $this->getJson($url.'/messages')->assertForbidden();
        $this->actingAs($other)->getJson($url)->assertNotFound();
        $this->actingAs($driver)->postJson($url.'/transition', ['action' => 'confirm'])->assertOk();
        $this->actingAs($passenger)->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.from.meeting_point', 'Частный ориентир Екатеринбург')->assertJsonMissingPath('data.trip.stops.1.meeting_point');
        $this->postJson($url.'/messages', ['body' => 'Встречаемся у входа.'])->assertCreated();
        $this->postJson($url.'/reviews', ['rating' => 5, 'body' => 'Рано'])->assertConflict();
        $this->actingAs($driver)->getJson($url.'/messages')->assertJsonPath('data.0.body', 'Встречаемся у входа.');
        $tripUrl = '/api/v1/trips/'.$trip['id'].'/transition';
        $this->postJson($tripUrl, ['action' => 'start'])->assertConflict();
        $this->travelTo(now()->parse('2026-12-13T04:10:00Z'));
        $this->postJson($tripUrl, ['action' => 'start'])->assertOk();
        $this->postJson($tripUrl, ['action' => 'finish'])->assertConflict();
        $this->postJson($url.'/transition', ['action' => 'board'])->assertJsonPath('data.status', 'boarded');
        $this->postJson($url.'/transition', ['action' => 'arrive'])->assertJsonPath('data.status', 'completed');
        $this->postJson($tripUrl, ['action' => 'finish'])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson($url.'/reviews', ['rating' => 5, 'body' => 'Всё удобно.'])->assertCreated();
        $this->actingAs($passenger)->postJson($url.'/reviews', ['rating' => 5, 'body' => 'Спасибо за поездку.'])->assertCreated();
        $this->postJson($url.'/reviews', ['rating' => 5, 'body' => 'Повтор.'])->assertConflict();
        $this->getJson('/api/v1/drivers/'.$driver->id.'/reviews')->assertJsonCount(1, 'data');
    }

    public function test_router_failure_preserves_draft_and_published_price(): void
    {
        $driver = User::factory()->create();
        $trip = $this->ride($driver);
        $this->app->bind(RoutePlanner::class, OsrmPlanner::class);
        Http::fakeSequence()->push(['code' => 'NoRoute'], 400)->push([], 503);
        $draft = $trip['draft'];
        $draft['departure_local'] = '2026-12-14T09:00';
        $url = '/api/v1/trips';
        $draftId = $this->actingAs($driver)->postJson($url, $draft)->assertCreated()->json('data.id');
        $this->postJson($url.'/'.$draftId.'/quote')->assertUnprocessable();
        $this->assertDatabaseHas('trips', ['id' => $draftId, 'status' => 'draft', 'route_version' => null]);
        $this->postJson($url.'/'.$draftId.'/quote')->assertServiceUnavailable();
        DB::table('fuel_rates')->insert(['fuel_type' => 'petrol', 'price_minor' => 9000, 'source' => 'Обновлённое значение', 'effective_at' => now()]);
        $this->getJson($url.'/'.$trip['id'])->assertOk()->assertJsonPath('data.segment.price_minor', 39000);
    }

    public function test_pending_requests_expire_without_reserving_capacity(): void
    {
        $driver = User::factory()->create();
        $passenger = User::factory()->create();
        $trip = $this->ride($driver);
        $booking = app(BookingFlow::class)->request($trip['id'], $passenger->id, $this->requestBody($trip), 'will-expire');
        $this->travelTo(now()->parse('2026-12-13T04:10:00Z'));
        app(BookingFlow::class)->expire();
        app(BookingFlow::class)->expire();
        $this->assertDatabaseHas('bookings', ['id' => $booking, 'status' => 'expired']);
        $this->assertSame(1, DB::table('ride_history')->where('booking_id', $booking)->where('status', 'expired')->count());
    }

    public function test_driver_cancellation_closes_confirmed_and_pending_requests_with_a_reason(): void
    {
        $driver = User::factory()->create();
        $first = User::factory()->create();
        $other = User::factory()->create();
        $trip = $this->ride($driver);
        $flow = app(BookingFlow::class);
        $accepted = $flow->request($trip['id'], $first->id, $this->requestBody($trip), 'cancel-first');
        $pending = $flow->request($trip['id'], $other->id, $this->requestBody($trip), 'cancel-pending');
        $flow->changeBooking($accepted, $driver->id, 'confirm');

        $action = ['action' => 'cancel', 'reason' => 'Изменилось время выезда.'];
        $path = '/api/v1/trips/'.$trip['id'].'/transition';
        $this->actingAs($other)->postJson($path, $action)->assertNotFound();
        $this->actingAs($driver)->postJson($path, $action)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertDatabaseHas('bookings', ['id' => $accepted, 'status' => 'cancelled']);
        $this->assertDatabaseHas('bookings', ['id' => $pending, 'status' => 'cancelled']);
        $this->assertDatabaseHas('ride_history', ['booking_id' => $accepted, 'reason' => $action['reason']]);
        $this->assertDatabaseHas('ride_notices', ['booking_id' => $pending, 'user_id' => $other->id, 'body' => 'Бронь отменена.']);
        $this->postJson('/api/v1/trips/'.$trip['id'].'/copy')->assertCreated()->assertJsonPath('data.status', 'draft');
    }

    public function test_interruption_preserves_completed_legs_and_closes_the_other_booking(): void
    {
        $driver = User::factory()->create();
        $trip = $this->ride($driver);
        $flow = app(BookingFlow::class);
        $arrived = $flow->request($trip['id'], User::factory()->create()->id, $this->requestBody($trip, 0, 1), 'arrived-first');
        $remaining = $flow->request($trip['id'], User::factory()->create()->id, $this->requestBody($trip, 1, 2), 'boarding-second');
        $flow->changeBooking($arrived, $driver->id, 'confirm');
        $flow->changeBooking($remaining, $driver->id, 'confirm');
        $this->travelTo(now()->parse('2026-12-13T04:10:00Z'));
        $flow->changeTrip($trip['id'], $driver->id, 'start', null);
        $flow->changeBooking($arrived, $driver->id, 'board');
        $flow->changeBooking($arrived, $driver->id, 'arrive');
        $this->actingAs($driver)->postJson('/api/v1/bookings/'.$remaining.'/transition', ['action' => 'no_show'])->assertConflict();
        $this->postJson('/api/v1/trips/'.$trip['id'].'/transition', ['action' => 'abort', 'reason' => 'Поломка автомобиля.'])
            ->assertOk()->assertJsonPath('data.status', 'interrupted');
        $this->assertDatabaseHas('bookings', ['id' => $arrived, 'status' => 'completed']);
        $this->assertDatabaseHas('bookings', ['id' => $remaining, 'status' => 'interrupted']);
    }
}
