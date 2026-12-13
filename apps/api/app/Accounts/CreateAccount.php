<?php

namespace App\Accounts;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\CreatesNewUsers;

final class CreateAccount implements CreatesNewUsers
{
    public function create(array $input): User
    {
        $input['email'] = Str::lower((string) ($input['email'] ?? ''));
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'email' => ['required', 'string', 'email:rfc', 'max:200', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', Password::min(12), 'max:64'],
            'accepted_terms' => ['accepted'],
        ])->validate();

        return User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
    }
}
