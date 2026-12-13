<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RideAccess
{
    public function handle(Request $request, Closure $next, string $level = 'verified'): Response
    {
        $user = $request->user();
        abort_if(! $user, 401, 'Войдите в аккаунт.');
        abort_if($user->suspended_at !== null, 403, 'Доступ к аккаунту ограничен модератором.');
        if ($level !== 'account') {
            abort_unless($user->hasVerifiedEmail(), 403, 'Подтвердите адрес электронной почты.');
        }
        if ($level === 'moderator') {
            abort_unless($user->is_moderator || $user->is_admin, 403, 'Для модерации нужны права модератора.');
        }
        if ($level === 'admin') {
            abort_unless($user->is_admin, 403, 'Управление командой доступно администратору.');
        }

        return $next($request);
    }
}
