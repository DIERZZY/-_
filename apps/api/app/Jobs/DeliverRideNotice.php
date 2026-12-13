<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

final class DeliverRideNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public readonly int $noticeId) {}

    public function handle(): void
    {
        $notice = DB::table('ride_notices')->join('users', 'users.id', '=', 'ride_notices.user_id')
            ->where('ride_notices.id', $this->noticeId)->whereNull('ride_notices.delivered_at')->whereNotNull('users.email_verified_at')
            ->select('ride_notices.body', 'ride_notices.booking_id', 'users.email')->first();
        if ($notice === null) {
            return;
        }

        $path = $notice->booking_id ? '/bookings/'.$notice->booking_id : '/account';
        Mail::raw($notice->body."\n\n".rtrim((string) config('app.url'), '/').$path, function (Message $message) use ($notice): void {
            $message->to($notice->email)->subject('Обновление поездки · По пути');
        });
        DB::table('ride_notices')->where('id', $this->noticeId)->update(['delivered_at' => now()]);
    }
}
