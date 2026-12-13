<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Password;

final class SendModeratorInvitation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public int $uniqueFor = 900;

    public function __construct(public readonly int $moderatorId) {}

    public function uniqueId(): string
    {
        return (string) $this->moderatorId;
    }

    public function handle(): void
    {
        $moderator = User::query()->whereKey($this->moderatorId)->where('is_moderator', true)
            ->whereNotNull('moderator_invited_at')->whereNull('email_verified_at')->whereNull('suspended_at')->first();
        if ($moderator === null) {
            return;
        }

        // Ссылка создаётся при отправке, поэтому одноразовый токен не хранится в очереди.
        $token = Password::broker((string) config('fortify.passwords'))->createToken($moderator);
        $moderator->sendPasswordResetNotification($token);
    }
}
