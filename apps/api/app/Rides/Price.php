<?php

namespace App\Rides;

use InvalidArgumentException;

final class Price
{
    /**
     * Расстояние хранится в метрах, расход в мл на 100 км, цены в копейках.
     * Целочисленное деление округляет цену отрезка вниз только один раз.
     */
    public static function perSeat(int $metres, int $millilitresPer100Km, int $kopecksPerLitre, int $offeredSeats): int
    {
        if ($metres < 1 || $metres > 30_000_000 || $millilitresPer100Km < 1 || $millilitresPer100Km > 80_000
            || $kopecksPerLitre < 1 || $kopecksPerLitre > 100_000 || $offeredSeats < 1 || $offeredSeats > 8) {
            throw new InvalidArgumentException('Параметры расчёта выходят за допустимые пределы.');
        }

        return intdiv($metres * $millilitresPer100Km * $kopecksPerLitre, 100_000_000 * ($offeredSeats + 1));
    }
}
