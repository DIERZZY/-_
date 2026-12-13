<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

final class VehicleFields
{
    public static function rules(string $parent = ''): array
    {
        $required = $parent === '' ? 'required' : 'required_with:'.$parent;
        $prefix = $parent === '' ? '' : $parent.'.';

        return [
            $prefix.'make' => [$required, 'string', 'max:60'],
            $prefix.'model' => [$required, 'string', 'max:60'],
            $prefix.'color' => [$required, 'string', 'max:40'],
            $prefix.'seats' => [$required, 'integer', 'between:1,8'],
            $prefix.'fuel_type' => [$required, Rule::in(['petrol', 'diesel'])],
            $prefix.'consumption_ml' => [$required, 'integer', 'between:2000,80000'],
        ];
    }
}
