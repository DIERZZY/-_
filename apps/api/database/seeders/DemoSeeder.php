<?php

namespace Database\Seeders;

use App\Models\User;
use App\Rides\TripEditor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DemoSeeder extends Seeder
{
    public function run(): void
    {
        abort_unless(app()->environment(['local', 'testing']), 403, 'Учебные записи доступны только локально.');
        $this->call(CatalogueSeeder::class);
        foreach (['petrol' => 6500, 'diesel' => 7600] as $fuel => $price) {
            if (! DB::table('fuel_rates')->where('fuel_type', $fuel)->exists()) {
                DB::table('fuel_rates')->insert(['fuel_type' => $fuel, 'price_minor' => $price, 'source' => 'Учебный справочник для локальной демонстрации', 'effective_at' => now()]);
            }
        }
        $users = [
            ['anna@example.test', 'Анна', false],
            ['roman@example.test', 'Роман', false],
            ['maria@example.test', 'Мария', false],
            ['passenger@example.test', 'Пассажир', false],
            ['moderator@example.test', 'Модератор', true],
        ];
        foreach ($users as [$email, $name, $staff]) {
            $user = User::firstOrCreate(['email' => $email], ['name' => $name, 'password' => 'Poputi-Demo-2026!']);
            if ($user->wasRecentlyCreated) {
                $user->forceFill(['email_verified_at' => now()]);
            }
            if ($staff) {
                $user->forceFill(['is_moderator' => true, 'is_admin' => true]);
            }
            if ($user->isDirty()) {
                $user->save();
            }
        }

        $routes = [
            ['anna@example.test', 'Skoda', 'Octavia', 'Белый', 7_000, '08:30', ['Екатеринбург', 'Каменск-Уральский', 'Курган']],
            ['roman@example.test', 'Kia', 'Rio', 'Серый', 7_500, '09:15', ['Челябинск', 'Екатеринбург']],
            ['maria@example.test', 'Hyundai', 'Solaris', 'Синий', 6_800, '10:40', ['Екатеринбург', 'Тюмень']],
        ];
        $editor = app(TripEditor::class);
        foreach ($routes as [$email, $make, $model, $color, $consumption, $time, $names]) {
            $driver = (int) User::where('email', $email)->value('id');
            $vehicle = DB::table('vehicles')->where('user_id', $driver)->where('make', $make)->value('id');
            $vehicle ??= DB::table('vehicles')->insertGetId([
                'user_id' => $driver, 'make' => $make, 'model' => $model, 'color' => $color, 'seats' => 3,
                'fuel_type' => 'petrol', 'consumption_ml' => $consumption, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (DB::table('trips')->where('driver_id', $driver)->where('status', 'published')->where('starts_at', '>', now())->exists()) {
                continue;
            }
            $points = [];
            foreach ($names as $name) {
                $place = DB::table('places')->where('name', $name)->orderByDesc('population')->first();
                $points[] = ['place_id' => $place->id, 'lat' => $place->lat, 'lng' => $place->lng, 'meeting_point' => 'Ориентир в центре города'];
            }
            $date = CarbonImmutable::now('Asia/Yekaterinburg')->addDay()->format('Y-m-d');
            $id = $editor->save($driver, ['vehicle_id' => $vehicle, 'offered_seats' => 3,
                'notes' => 'Демонстрационная поездка. Маршрут рассчитан по дорожному графу.',
                'departure_local' => $date.'T'.$time, 'stops' => $points,
            ]);
            $editor->quote($id, $driver);
            $editor->publish($id, $driver, DB::table('trips')->where('id', $id)->value('route_version'));
        }
    }
}
