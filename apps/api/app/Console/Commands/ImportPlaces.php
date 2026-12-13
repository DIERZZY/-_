<?php

namespace App\Console\Commands;

use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use SplFileObject;

final class ImportPlaces extends Command
{
    protected $signature = 'rides:import-places {data : Extracted GeoNames RU.txt} {--regions= : GeoNames admin1CodesASCII.txt}';

    protected $description = 'Import Russian populated places, time zones and alternative names';

    public function handle(): int
    {
        $path = (string) $this->argument('data');
        if (! is_readable($path)) {
            $this->error('Файл населённых пунктов недоступен.');

            return self::FAILURE;
        }

        $zones = array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
        $regions = $this->regions();
        $file = new SplFileObject($path);
        $batch = [];
        $count = 0;
        foreach ($file as $line) {
            $fields = explode("\t", rtrim($line, "\r\n"));
            if (count($fields) < 19 || $fields[6] !== 'P' || $fields[8] !== 'RU' || ! isset($zones[$fields[17]])
                || in_array($fields[7], ['PPLX', 'PPLQ', 'PPLH', 'PPLW'], true)) {
                continue;
            }
            $alternate = explode(',', $fields[3]);
            $name = $fields[1];
            if (preg_match('/\p{Cyrillic}/u', $name) !== 1) {
                foreach ($alternate as $variant) {
                    if (preg_match('/\p{Cyrillic}/u', $variant) === 1) {
                        $name = $variant;
                        break;
                    }
                }
            }
            $population = max(0, (int) $fields[14]);
            $batch[] = [
                'source_key' => 'geonames:'.$fields[0], 'name' => mb_substr($name, 0, 160),
                'region' => $regions['RU.'.$fields[10]] ?? 'Россия',
                'search_name' => mb_substr(str_replace('ё', 'е', mb_strtolower($name)), 0, 180),
                'aliases' => mb_substr(str_replace('ё', 'е', mb_strtolower($fields[2].','.$fields[3])), 0, 500),
                'timezone' => $fields[17], 'lat' => $fields[4], 'lng' => $fields[5], 'population' => $population,
                'radius_m' => match (true) {
                    $population >= 2_000_000 => 54000, $population >= 450_000 => 34000, $population >= 100_000 => 22000, default => 12000
                },
            ];
            if (count($batch) === 400) {
                $count += $this->write($batch);
                $batch = [];
            }
        }
        $count += $this->write($batch);
        $this->info('Загружено записей GeoNames: '.$count);

        return $count > 0 ? self::SUCCESS : self::FAILURE;
    }

    private function write(array $rows): int
    {
        if ($rows !== []) {
            DB::table('places')->upsert($rows, ['source_key'], ['aliases', 'population']);
        }

        return count($rows);
    }

    private function regions(): array
    {
        $names = [
            'RU.71' => 'Свердловская область', 'RU.40' => 'Курганская область', 'RU.78' => 'Тюменская область',
            'RU.13' => 'Челябинская область', 'RU.48' => 'Москва', 'RU.66' => 'Санкт-Петербург',
        ];
        $source = $this->option('regions');
        if (is_string($source) && is_readable($source)) {
            foreach (new SplFileObject($source) as $line) {
                $fields = explode("\t", rtrim($line, "\r\n"));
                if (isset($fields[1]) && str_starts_with($fields[0], 'RU.')) {
                    $names[$fields[0]] ??= mb_substr($fields[1], 0, 160);
                }
            }
        }

        return $names;
    }
}
