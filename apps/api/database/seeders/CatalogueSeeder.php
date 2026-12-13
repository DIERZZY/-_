<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class CatalogueSeeder extends Seeder
{
    public function run(): void
    {
        $cities = [
            [1486209, 'Екатеринбург', 'Свердловская область', 'Asia/Yekaterinburg', 56.83893, 60.60570, 1500000, 32000],
            [1504826, 'Каменск-Уральский', 'Свердловская область', 'Asia/Yekaterinburg', 56.41850, 61.93290, 160000, 16000],
            [1501321, 'Курган', 'Курганская область', 'Asia/Yekaterinburg', 55.44130, 65.34110, 300000, 21000],
            [1488754, 'Тюмень', 'Тюменская область', 'Asia/Yekaterinburg', 57.15222, 65.52722, 800000, 31000],
            [1508291, 'Челябинск', 'Челябинская область', 'Asia/Yekaterinburg', 55.15935, 61.40258, 1180000, 30000],
            [524901, 'Москва', 'Москва', 'Europe/Moscow', 55.75222, 37.61556, 12500000, 54000],
            [498817, 'Санкт-Петербург', 'Санкт-Петербург', 'Europe/Moscow', 59.93863, 30.31413, 5400000, 47000],
            [1496747, 'Новосибирск', 'Новосибирская область', 'Asia/Novosibirsk', 55.04111, 82.93444, 1620000, 40000],
            [511196, 'Пермь', 'Пермский край', 'Asia/Yekaterinburg', 58.01046, 56.25017, 1030000, 30000],
        ];
        foreach ($cities as [$id, $name, $region, $zone, $lat, $lng, $population, $radius]) {
            $key = 'geonames:'.$id;
            if (! DB::table('places')->where('source_key', $key)->exists()) {
                DB::table('places')->insert([
                    'source_key' => $key, 'name' => $name, 'region' => $region, 'search_name' => str_replace('ё', 'е', mb_strtolower($name)),
                    'timezone' => $zone, 'lat' => $lat, 'lng' => $lng, 'population' => $population, 'radius_m' => $radius,
                ]);
            }
        }
    }
}
