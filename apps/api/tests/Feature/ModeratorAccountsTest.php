<?php

namespace Tests\Feature;

use App\Jobs\SendModeratorInvitation;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class ModeratorAccountsTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNTS = '/api/v1/moderation/accounts';

    public function test_account_management_requires_a_verified_administrator(): void
    {
        Queue::fake([SendModeratorInvitation::class]);
        $pending = User::factory()->unverified()->create(['is_moderator' => true, 'moderator_invited_at' => now()]);
        $path = self::ACCOUNTS.'/'.$pending->id.'/resend';
        $payload = ['name' => 'Новый модератор', 'email' => 'invite-denied@example.test'];

        $this->getJson(self::ACCOUNTS)->assertUnauthorized();
        $this->postJson(self::ACCOUNTS, $payload)->assertUnauthorized();
        $this->postJson($path)->assertUnauthorized();

        $restrictedAccounts = [
            User::factory()->create(),
            User::factory()->create(['is_moderator' => true]),
            User::factory()->unverified()->create(['is_admin' => true]),
            User::factory()->create(['is_admin' => true, 'suspended_at' => now()]),
        ];
        foreach ($restrictedAccounts as $account) {
            $this->actingAs($account)->getJson(self::ACCOUNTS)->assertForbidden();
            $this->postJson(self::ACCOUNTS, $payload)->assertForbidden();
            $this->postJson($path)->assertForbidden();
            $this->postJson(self::ACCOUNTS.'/999999/resend')->assertForbidden();
        }
        Queue::assertNothingPushed();
        $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
    }

    public function test_administrator_can_invite_a_moderator_and_duplicate_queued_delivery_is_prevented(): void
    {
        Queue::fake([SendModeratorInvitation::class]);
        $admin = User::factory()->create(['is_admin' => true]);
        $request = ['name' => 'Новый модератор', 'email' => 'Moderator-Invite@Example.Test', 'is_admin' => true];

        $this->actingAs($admin)->getJson('/api/v1/moderation/reports')->assertOk();
        $id = $this->postJson(self::ACCOUNTS, $request)->assertCreated()
            ->assertJsonPath('data.email', 'moderator-invite@example.test')->assertJsonPath('data.status', 'invited')
            ->assertJsonPath('data.is_admin', false)->assertJsonMissingPath('data.password')->json('data.id');

        $this->assertDatabaseHas('users', ['id' => $id, 'is_moderator' => true, 'is_admin' => false, 'email_verified_at' => null]);
        $this->assertDatabaseHas('moderation_events', ['action' => 'invite_moderator', 'moderator_id' => $admin->id]);
        Queue::assertPushed(SendModeratorInvitation::class, fn (SendModeratorInvitation $job) => $job->moderatorId === $id);
        $this->getJson(self::ACCOUNTS)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.is_admin', true)->assertJsonPath('data.1.id', $id);

        $this->postJson(self::ACCOUNTS, $request)->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson(self::ACCOUNTS, ['name' => 'Модератор', 'email' => 'invalid'])->assertUnprocessable()
            ->assertJsonValidationErrors('email');
        $this->postJson(self::ACCOUNTS.'/'.$id.'/resend')->assertAccepted();
        $this->assertDatabaseHas('moderation_events', ['action' => 'resend_moderator_invitation', 'moderator_id' => $admin->id]);
        Queue::assertPushed(SendModeratorInvitation::class, 1);

        $plainUser = User::factory()->create();
        $activeModerator = User::factory()->create(['is_moderator' => true]);
        $this->postJson(self::ACCOUNTS.'/'.$plainUser->id.'/resend')->assertNotFound();
        $this->postJson(self::ACCOUNTS.'/'.$activeModerator->id.'/resend')->assertConflict();
    }

    public function test_invitation_confirms_the_moderators_email_on_first_password_setup(): void
    {
        Notification::fake();
        $moderator = User::factory()->unverified()->create(['is_moderator' => true, 'moderator_invited_at' => now()]);

        (new SendModeratorInvitation($moderator->id))->handle();
        $notice = Notification::sent($moderator, ResetPassword::class)->first();
        $this->assertSame('Приглашение в команду модерации · По пути', $notice->toMail($moderator)->subject);
        $password = 'Invited-moderator-pass-2026';
        $reset = ['email' => $moderator->email, 'token' => $notice->token, 'password' => $password, 'password_confirmation' => $password];
        $this->postJson('/api/v1/auth/reset-password', $reset)->assertOk();

        $this->assertTrue($moderator->fresh()->hasVerifiedEmail());
        $this->assertNull($moderator->fresh()->moderator_invited_at);
        $this->postJson('/api/v1/auth/reset-password', $reset)->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['email' => $moderator->email, 'password' => $password])->assertOk();
        $this->getJson('/api/v1/moderation/reports')->assertOk();
        $this->getJson(self::ACCOUNTS)->assertForbidden();
        (new SendModeratorInvitation($moderator->id))->handle();
        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_legacy_moderator_signs_in_with_password_without_a_second_factor(): void
    {
        $moderator = User::factory()->create([
            'is_moderator' => true,
            'two_factor_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/login', ['email' => $moderator->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('message', 'Вход выполнен.')->assertJsonMissingPath('two_factor');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.is_moderator', true)
            ->assertJsonMissingPath('data.two_factor_enabled');
        $this->getJson('/api/v1/moderation/reports')->assertOk();
        $this->postJson('/api/v1/auth/user/two-factor-authentication')->assertNotFound();
    }

    public function test_older_open_reports_are_available_on_the_next_page_before_closed_reports(): void
    {
        $moderator = User::factory()->create(['is_moderator' => true]);
        $report = [
            'reporter_id' => $moderator->id, 'target_type' => 'user', 'target_id' => $moderator->id,
            'created_at' => now(),
        ];
        $open = array_map(fn (int $number) => $report + ['body' => 'Открытое обращение '.$number, 'status' => 'open'], range(1, 31));
        DB::table('ride_reports')->insert([...$open, $report + ['body' => 'Решённое обращение', 'status' => 'resolved']]);

        $this->actingAs($moderator)->getJson('/api/v1/moderation/reports?page=1')->assertOk()
            ->assertJsonCount(30, 'data')->assertJsonPath('data.0.body', 'Открытое обращение 31')
            ->assertJsonPath('meta.total', 32)->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/v1/moderation/reports?page=2')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.current_page', 2)->assertJsonPath('data.0.body', 'Открытое обращение 1')
            ->assertJsonPath('data.1.body', 'Решённое обращение');
    }
}
