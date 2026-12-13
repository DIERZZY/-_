<?php

namespace Tests\Feature;

use App\Models\User;
use App\Rides\BookingFlow;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\RideScenario;
use Tests\TestCase;

final class ConcurrentBookingTest extends TestCase
{
    use DatabaseMigrations, RideScenario;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! str_ends_with(DB::getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires a dedicated PostgreSQL database ending in _test.');
        }
    }

    public function test_two_database_connections_compete_for_the_last_seat(): void
    {
        $this->travelTo(now()->parse('2026-12-12T10:00:00Z'));
        $driver = User::factory()->create();
        $ride = $this->ride($driver, 1, now()->addDay()->setTimezone('Asia/Yekaterinburg')->format('Y-m-d\TH:i'));
        // The helper PHP processes use the real clock, so the trip must be future in both clocks.
        DB::table('trips')->where('id', $ride['id'])->update(['starts_at' => new \DateTimeImmutable('now +7 days', new \DateTimeZone('UTC'))]);
        $ids = [
            app(BookingFlow::class)->request($ride['id'], User::factory()->create()->id, $this->requestBody($ride), 'concurrent-first'),
            app(BookingFlow::class)->request($ride['id'], User::factory()->create()->id, $this->requestBody($ride), 'concurrent-second'),
        ];
        $prefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'poputi-'.Str::uuid();
        $barrier = $prefix.'.go';
        $ready = [$prefix.'.a', $prefix.'.b'];
        $processes = [];
        // The Windows worker needs its own extensions when PHPUnit receives them as CLI arguments.
        $args = PHP_OS_FAMILY === 'Windows' ? [
            '-n', '-d', 'extension_dir=ext',
            '-d', 'extension=openssl', '-d', 'extension=pdo_pgsql', '-d', 'extension=mbstring',
        ] : [];
        $workingDirectory = PHP_OS_FAMILY === 'Windows' ? dirname(PHP_BINARY) : base_path();

        try {
            foreach ($ids as $i => $id) {
                $process = new Process(array_merge([PHP_BINARY], $args, [base_path('tests/Fixtures/confirm-worker.php'), (string) $id, (string) $driver->id, $ready[$i], $barrier]), $workingDirectory);
                $process->setTimeout(20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((! is_file($ready[0]) || ! is_file($ready[1])) && microtime(true) < $deadline) {
                usleep(20_000);
                clearstatcache();
            }
            $this->assertFileExists($ready[0], $processes[0]->getErrorOutput());
            $this->assertFileExists($ready[1], $processes[1]->getErrorOutput());
            file_put_contents($barrier, 'go');
            $results = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $results[] = trim($process->getOutput());
            }
            $this->assertEqualsCanonicalizing(['confirmed', 'status=409'], $results);
            $this->assertSame(1, DB::table('bookings')->where('trip_id', $ride['id'])->where('status', 'confirmed')->count());
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
            foreach (array_merge($ready, [$barrier]) as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
