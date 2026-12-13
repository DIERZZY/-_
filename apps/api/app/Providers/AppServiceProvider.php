<?php

namespace App\Providers;

use App\Rides\OsrmPlanner;
use App\Rides\RoutePlanner;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(RoutePlanner::class, OsrmPlanner::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('ride-write', fn (Request $request) => Limit::perMinute(30)->by($this->rateLimitKey($request)));
        RateLimiter::for('route-quote', fn (Request $request) => Limit::perMinute(10)->by($this->rateLimitKey($request)));
        RateLimiter::for('public-search', fn (Request $request) => Limit::perMinute(150)->by((string) $request->ip()));
        $clock = config('rides.test_clock_file');
        if ($this->app->environment('testing') && is_string($clock) && is_file($clock)) {
            $instant = trim((string) file_get_contents($clock));
            if ($instant !== '') {
                Carbon::setTestNow($instant);
                CarbonImmutable::setTestNow($instant);
            }
        }
    }

    private function rateLimitKey(Request $request): string
    {
        $user = $request->user();

        return (string) ($user ? $user->getAuthIdentifier() : $request->ip());
    }
}
