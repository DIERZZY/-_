<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class DraftTripRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'vehicle_id' => ['required_without:vehicle', 'prohibits:vehicle', 'integer', 'min:1'],
            'vehicle' => ['required_without:vehicle_id', 'array:make,model,color,seats,fuel_type,consumption_ml',
                'required_array_keys:make,model,color,seats,fuel_type,consumption_ml'],
            'offered_seats' => ['required', 'integer', 'between:1,8'],
            'departure_local' => ['required', 'date_format:Y-m-d\TH:i'],
            'notes' => ['nullable', 'string', 'max:1200'],
            'revision' => [$this->isMethod('patch') ? 'required' : 'sometimes', 'integer', 'min:1'],
            'stops' => ['required', 'array', 'list', 'between:2,7'],
            'stops.*' => ['required', 'array:place_id,meeting_point,lat,lng'],
            'stops.*.place_id' => ['required', 'integer', 'distinct', 'exists:places,id'],
            'stops.*.meeting_point' => ['required', 'string', 'max:180'],
            'stops.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'stops.*.lng' => ['required', 'numeric', 'between:-180,180'],
        ] + VehicleFields::rules('vehicle');
    }

    public function messages(): array
    {
        return ['stops.*.place_id.distinct' => 'Укажите разные населённые пункты в порядке движения.'];
    }
}
