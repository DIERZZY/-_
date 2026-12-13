<?php

use App\Rides\BookingFlow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::getDriverName() !== 'pgsql' || ! str_ends_with(DB::getDatabaseName(), '_test')) {
    exit(4);
}
[$script, $booking, $driver, $ready, $go] = $argv;
file_put_contents($ready, 'ready');
$deadline = microtime(true) + 10;
while (! is_file($go)) {
    if (microtime(true) > $deadline) {
        exit(5);
    }
    usleep(20_000);
    clearstatcache(true, $go);
}
try {
    $app->make(BookingFlow::class)->changeBooking((int) $booking, (int) $driver, 'confirm');
    echo 'confirmed';
} catch (HttpExceptionInterface $error) {
    echo 'status='.$error->getStatusCode();
}
