<?php

namespace Tests\Unit;

use App\Rides\Price;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PriceTest extends TestCase
{
    public function test_places_share_estimated_fuel_and_driver_pays_a_share(): void
    {
        $first = Price::perSeat(100_000, 8000, 6500, 3);
        $second = Price::perSeat(200_000, 8000, 6500, 3);
        $this->assertSame(13_000, $first);
        $this->assertSame(26_000, $second);
        $this->assertSame(78_000, ($first + $second) * 2);
        $this->assertLessThanOrEqual(156_000, ($first + $second) * 4);
    }

    public function test_fractional_kopecks_are_rounded_down_on_each_leg(): void
    {
        $this->assertSame(0, Price::perSeat(1, 8123, 6599, 3));
        $this->assertSame(13_400, Price::perSeat(100_000, 8123, 6599, 3));
        $this->assertSame(52, Price::perSeat(401, 8000, 6500, 3));
    }

    public function test_rejects_unreasonable_distance(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Price::perSeat(0, 8000, 6500, 3);
    }
}
