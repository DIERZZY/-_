<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Support\RideScenario;
use Tests\TestCase;

final class AccountFlowTest extends TestCase
{
    use RefreshDatabase, RideScenario;

    public function test_sign_up_sends_verification_and_business_actions_require_it(): void
    {
        Notification::fake();
        $registration = [
            'name' => 'Новый пассажир', 'email' => 'new@example.test', 'password' => 'A-local-password-2026',
            'password_confirmation' => 'A-local-password-2026', 'accepted_terms' => true, 'is_admin' => true, 'is_moderator' => true,
        ];
        $this->postJson('/api/v1/auth/register', $registration)->assertCreated();
        $user = User::where('email', $registration['email'])->firstOrFail();
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.email_verified', false)
            ->assertJsonPath('data.is_admin', false)->assertJsonPath('data.is_moderator', false);
        $this->getJson('/api/v1/vehicles')->assertForbidden();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/register', $registration)->assertUnprocessable();
    }

    public function test_password_token_can_only_be_used_once(): void
    {
        $user = User::factory()->create();
        $data = ['email' => $user->email, 'token' => Password::createToken($user), 'password' => 'Changed-password-1234', 'password_confirmation' => 'Changed-password-1234'];
        $this->postJson('/api/v1/auth/reset-password', $data)->assertOk();
        $this->assertTrue(Hash::check($data['password'], $user->fresh()->password));
        $this->postJson('/api/v1/auth/reset-password', $data)->assertUnprocessable();
    }

    public function test_moderation_requires_a_staff_role_and_verified_email(): void
    {
        $pending = User::factory()->unverified()->create(['is_moderator' => true]);
        $moderator = User::factory()->create(['is_moderator' => true]);

        $this->actingAs($pending)->getJson('/api/v1/moderation/reports')->assertForbidden();
        $this->actingAs($moderator)->postJson('/api/v1/moderation/fuel-rates', [
            'fuel_type' => 'diesel', 'price_minor' => 6825, 'source' => 'Демонстрационное значение',
        ])->assertCreated();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/moderation/fuel-rates')->assertForbidden();
        $this->assertDatabaseHas('moderation_events', ['action' => 'fuel_rate', 'moderator_id' => $moderator->id]);
    }

    public function test_erasure_removes_the_precise_meeting_point_from_retained_trip_history(): void
    {
        $this->travelTo(now()->parse('2026-12-12T10:00:00Z'));
        $driver = User::factory()->create();
        $trip = $this->ride($driver);
        $stop = $trip['stops']->first();
        DB::table('trip_stops')->where('id', $stop->id)->update(['lat' => $stop->lat + 0.001, 'lng' => $stop->lng + 0.001]);

        $this->getJson('/api/v1/me/export')->assertUnauthorized();
        $this->actingAs($driver)->getJson('/api/v1/me/export')->assertOk()
            ->assertJsonPath('profile.email', $driver->email)->assertJsonMissingPath('profile.password');
        $this->postJson('/api/v1/me/deletion-request', ['password' => 'incorrect'])->assertUnprocessable();
        $this->postJson('/api/v1/me/deletion-request', ['password' => 'password'])->assertOk();
        $this->postJson('/api/v1/me/deletion-request', ['password' => 'password'])->assertOk();
        $this->assertDatabaseCount('ride_reports', 1);
        $request = DB::table('ride_reports')->where('reporter_id', $driver->id)->first();
        $resolve = '/api/v1/moderation/reports/'.$request->id.'/resolve';
        $action = ['action' => 'erase_account', 'reason' => 'Проверен запрос владельца аккаунта.'];

        $moderator = User::factory()->create(['is_moderator' => true]);
        $this->actingAs($moderator)->postJson($resolve, $action)->assertConflict();
        $this->actingAs($driver)->postJson('/api/v1/trips/'.$trip['id'].'/transition', [
            'action' => 'cancel', 'reason' => 'Отмена перед удалением аккаунта.',
        ])->assertOk();
        $this->actingAs($moderator)->postJson($resolve, $action)->assertOk();

        $this->assertDatabaseHas('trip_stops', [
            'id' => $stop->id, 'place_id' => $stop->place_id, 'lat' => $stop->lat, 'lng' => $stop->lng,
            'meeting_point' => 'Точка встречи удалена',
        ]);
        $this->assertDatabaseHas('trips', ['id' => $trip['id'], 'geometry' => null, 'status' => 'cancelled']);
        $this->assertDatabaseMissing('users', ['email' => $driver->email]);
    }
}
