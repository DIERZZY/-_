<?php

namespace App\Accounts;

use Laravel\Fortify\Contracts\VerifyEmailResponse;

final class EmailVerifiedResponse implements VerifyEmailResponse
{
    public function toResponse($request)
    {
        return $request->expectsJson() ? response()->noContent() : redirect('/account?verified=1');
    }
}
