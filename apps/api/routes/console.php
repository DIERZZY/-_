<?php

use App\Models\User;
use App\Rides\BookingFlow;
use App\Rides\BookingPayments;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('rides:expire', function (BookingFlow $flow): void {
    $flow->expire();
})->purpose('Expire unanswered requests and overdue trips');

Artisan::command('rides:moderator {email} {--admin : Назначить роль администратора}', function (string $email): int {
    $user = User::query()->where('email', mb_strtolower($email))->first();
    if (! $user || ! $user->hasVerifiedEmail()) {
        $this->error('Сначала подтвердите почту аккаунта.');

        return 1;
    }
    $role = $this->option('admin') ? 'is_admin' : 'is_moderator';
    $user->forceFill([$role => true])->save();
    $this->info($role === 'is_admin' ? 'Права администратора назначены.' : 'Права модератора назначены.');

    return 0;
})->purpose('Grant moderation or administrator rights to an existing verified account');

Schedule::command('rides:expire')->everyMinute()->withoutOverlapping(10);

Artisan::command('rides:payments-reconcile', function (BookingPayments $payments): void {
    $payments->reconcileDue();
})->purpose('Reconcile confirmed YooKassa payments, refunds and driver payouts');

Schedule::command('rides:payments-reconcile')->everyMinute()->withoutOverlapping(10);
