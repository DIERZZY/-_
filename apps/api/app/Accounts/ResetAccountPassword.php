<?php

namespace App\Accounts;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

final class ResetAccountPassword implements ResetsUserPasswords
{
    public function reset($user, array $input): void
    {
        $data = Validator::make($input, ['password' => ['required', 'string', 'confirmed', Password::min(12), 'max:64']])->validate();
        /** @var User $user */
        DB::transaction(function () use ($user, $data): void {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            $updates = ['password' => $data['password'], 'remember_token' => null];
            if ($current->is_moderator && $current->moderator_invited_at !== null) {
                // Одноразовая ссылка подтверждает владение почтой приглашённого модератора.
                $updates += ['email_verified_at' => now(), 'moderator_invited_at' => null];
            }
            $current->forceFill($updates)->save();
            if (config('session.driver') === 'database') {
                DB::table('sessions')->where('user_id', $current->id)->delete();
            }
        });
    }
}
