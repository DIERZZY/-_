<?php

namespace App\Http\Controllers;

use App\Http\Requests\VehicleFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class VehicleController
{
    public function index(Request $request): JsonResponse
    {
        $items = DB::table('vehicles')->where('user_id', $request->user()->id)->whereNull('archived_at')
            ->orderBy('id')->get()->map($this->view(...));

        return response()->json(['data' => $items]);
    }

    public function save(Request $request, ?int $vehicle = null): JsonResponse
    {
        $data = $request->validate(VehicleFields::rules());
        $driver = $request->user()->id;
        $id = DB::transaction(function () use ($data, $driver, $vehicle): int {
            DB::table('users')->where('id', $driver)->lockForUpdate()->first();
            if ($vehicle === null) {
                return (int) DB::table('vehicles')->insertGetId($data + ['user_id' => $driver, 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->ownedInactive($vehicle, $driver)->update($data + ['updated_at' => now()]);

            return $vehicle;
        });

        return response()->json(['data' => $this->view(DB::table('vehicles')->find($id))], $vehicle === null ? 201 : 200);
    }

    public function archive(Request $request, int $vehicle): Response
    {
        $driver = $request->user()->id;
        DB::transaction(function () use ($driver, $vehicle): void {
            DB::table('users')->where('id', $driver)->lockForUpdate()->first();
            $this->ownedInactive($vehicle, $driver)->update(['archived_at' => now(), 'updated_at' => now()]);
        });

        return response()->noContent();
    }

    private function ownedInactive(int $vehicle, int $driver)
    {
        $item = DB::table('vehicles')->where('id', $vehicle)->where('user_id', $driver)->whereNull('archived_at');
        abort_if(! $item->exists(), 404, 'Автомобиль не найден.');
        abort_if(DB::table('trips')->where('vehicle_id', $vehicle)->whereIn('status', ['published', 'in_progress'])->exists(), 409, 'Автомобиль участвует в активной поездке.');

        return $item;
    }

    private function view(object $row): array
    {
        return [
            'id' => (int) $row->id, 'make' => $row->make, 'model' => $row->model, 'color' => $row->color,
            'seats' => (int) $row->seats, 'fuel_type' => $row->fuel_type, 'consumption_ml' => (int) $row->consumption_ml,
        ];
    }
}
