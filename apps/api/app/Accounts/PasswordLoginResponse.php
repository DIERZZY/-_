<?php

namespace App\Accounts;

use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

final class PasswordLoginResponse implements LoginResponse
{
    public function toResponse($request): Response
    {
        return $request->wantsJson()
            ? response()->json(['message' => 'Вход выполнен.'])
            : redirect()->intended(Fortify::redirects('login'));
    }
}
