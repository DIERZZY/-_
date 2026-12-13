<?php

namespace App\Providers;

use App\Accounts\CreateAccount;
use App\Accounts\EmailVerifiedResponse;
use App\Accounts\PasswordLoginResponse;
use App\Accounts\PrivateResetLinkResponse;
use App\Accounts\ResetAccountPassword;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\VerifyEmailResponse;
use Laravel\Fortify\Fortify;

final class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(VerifyEmailResponse::class, EmailVerifiedResponse::class);
        $this->app->singleton(LoginResponse::class, PasswordLoginResponse::class);
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, PrivateResetLinkResponse::class);
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, PrivateResetLinkResponse::class);
    }

    public function boot(): void
    {
        Fortify::createUsersUsing(CreateAccount::class);
        Fortify::resetUserPasswordsUsing(ResetAccountPassword::class);
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(6)->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('auth-requests', fn (Request $request) => Limit::perMinute(30)->by((string) $request->ip()));
        $passwordUrl = fn (User $user, string $token): string => rtrim((string) config('app.url'), '/').'/auth/reset?'.http_build_query([
            'token' => $token, 'email' => $user->getEmailForPasswordReset(),
        ], '', '&', PHP_QUERY_RFC3986);
        ResetPassword::createUrlUsing($passwordUrl);
        VerifyEmail::toMailUsing(fn ($user, string $url) => (new MailMessage)
            ->subject('Подтвердите почту · По пути')
            ->greeting('Здравствуйте, '.$user->name.'!')
            ->line('Подтвердите адрес электронной почты, чтобы бронировать места и публиковать поездки.')
            ->action('Подтвердить почту', $url)->salutation('Команда «По пути»'));
        ResetPassword::toMailUsing(function (User $user, string $token) use ($passwordUrl): MailMessage {
            $invited = $user->moderator_invited_at !== null;

            return (new MailMessage)
                ->subject(($invited ? 'Приглашение в команду модерации' : 'Восстановление пароля').' · По пути')
                ->greeting('Здравствуйте, '.$user->name.'!')
                ->line($invited ? 'Вас пригласили стать модератором. Задайте пароль, чтобы подтвердить адрес и войти.'
                    : 'Вы запросили ссылку для восстановления пароля.')
                ->action($invited ? 'Задать пароль' : 'Установить новый пароль', $passwordUrl($user, $token))
                ->salutation('Команда «По пути»');
        });
    }
}
