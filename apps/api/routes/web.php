<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BookingPaymentController;
use App\Http\Controllers\ModerationController;
use App\Http\Controllers\TripController;
use App\Http\Controllers\VehicleController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::pattern('trip', '[0-9]+');
Route::pattern('booking', '[0-9]+');
Route::pattern('vehicle', '[0-9]+');
Route::pattern('notice', '[0-9]+');
Route::pattern('report', '[0-9]+');
Route::pattern('driver', '[0-9]+');
Route::pattern('moderator', '[0-9]+');

Route::get('/maps/region.pmtiles', function () {
    $file = (string) config('rides.map_file');
    abort_unless(is_file($file), 404);

    return response()->file($file, ['Content-Type' => 'application/vnd.pmtiles', 'Cache-Control' => 'public, max-age=3600']);
});

Route::prefix('api/v1')->group(function (): void {
    Route::post('/webhooks/yookassa', [BookingPaymentController::class, 'webhook'])->middleware('throttle:120,1');
    Route::get('/health/ready', function () {
        DB::select('select 1');

        return response()->json(['status' => 'ok']);
    });

    Route::middleware('throttle:public-search')->group(function (): void {
        Route::get('/places', [AccountController::class, 'places']);
        Route::get('/trips', [TripController::class, 'index']);
        Route::get('/trips/{trip}', [TripController::class, 'show']);
        Route::get('/drivers/{driver}/reviews', [ModerationController::class, 'reviews']);
    });

    Route::middleware('ride-access:account')->group(function (): void {
        Route::get('/auth/me', [AccountController::class, 'me']);
        Route::patch('/auth/me', [AccountController::class, 'name'])->middleware('throttle:ride-write');
        Route::get('/me/export', [AccountController::class, 'export'])->middleware('throttle:5,1');
        Route::post('/me/deletion-request', [AccountController::class, 'requestDeletion'])->middleware('throttle:5,1');
    });

    Route::middleware('ride-access')->group(function (): void {
        Route::get('/me/payout-details', [BookingPaymentController::class, 'payoutDetails']);
        Route::patch('/me/payout-details', [BookingPaymentController::class, 'changePayoutDetails'])->middleware('throttle:5,1');
        Route::middleware('throttle:10,1')->group(function (): void {
            Route::post('/bookings/{booking}/payment', [BookingPaymentController::class, 'create']);
            Route::post('/bookings/{booking}/payment/refresh', [BookingPaymentController::class, 'refresh']);
            Route::post('/bookings/{booking}/payment/retry-payout', [BookingPaymentController::class, 'retryPayout']);
        });
        Route::get('/vehicles', [VehicleController::class, 'index']);
        Route::get('/me/trips', [TripController::class, 'mine']);
        Route::get('/me/bookings', [BookingController::class, 'index']);
        Route::get('/me/notices', [AccountController::class, 'notices']);
        Route::get('/bookings/{booking}', [BookingController::class, 'show']);
        Route::get('/bookings/{booking}/messages', [BookingController::class, 'messages']);

        Route::middleware('throttle:ride-write')->group(function (): void {
            Route::post('/vehicles', [VehicleController::class, 'save']);
            Route::patch('/vehicles/{vehicle}', [VehicleController::class, 'save']);
            Route::delete('/vehicles/{vehicle}', [VehicleController::class, 'archive']);
            Route::post('/trips', [TripController::class, 'create']);
            Route::patch('/trips/{trip}', [TripController::class, 'update']);
            Route::post('/trips/{trip}/quote', [TripController::class, 'quote'])->middleware('throttle:route-quote');
            Route::post('/trips/{trip}/publish', [TripController::class, 'publish']);
            Route::post('/trips/{trip}/transition', [TripController::class, 'transition']);
            Route::post('/trips/{trip}/copy', [TripController::class, 'copy']);
            Route::post('/trips/{trip}/bookings', [BookingController::class, 'create']);
            Route::post('/bookings/{booking}/transition', [BookingController::class, 'transition']);
            Route::post('/bookings/{booking}/messages', [BookingController::class, 'message']);
            Route::post('/bookings/{booking}/reviews', [BookingController::class, 'review']);
            Route::post('/reports', [ModerationController::class, 'report']);
            Route::post('/me/notices/{notice}/read', [AccountController::class, 'readNotice']);
        });
    });

    Route::prefix('moderation')->middleware('ride-access:moderator')->group(function (): void {
        Route::get('/reports', [ModerationController::class, 'reports']);
        Route::get('/reports/{report}', [ModerationController::class, 'inspect']);
        Route::post('/reports/{report}/resolve', [ModerationController::class, 'resolve'])->middleware('throttle:ride-write');
        Route::get('/fuel-rates', [ModerationController::class, 'fuelRates']);
        Route::post('/fuel-rates', [ModerationController::class, 'createRate'])->middleware('throttle:ride-write');
    });

    Route::prefix('moderation/accounts')->middleware('ride-access:admin')->group(function (): void {
        Route::get('/', [ModerationController::class, 'moderatorAccounts']);
        Route::post('/', [ModerationController::class, 'inviteModerator'])->middleware('throttle:ride-write');
        Route::post('/{moderator}/resend', [ModerationController::class, 'resendModeratorInvitation'])->middleware('throttle:ride-write');
    });
});
