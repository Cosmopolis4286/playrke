<?php

namespace App\Http\Requests\Games\Common;

use App\Http\Requests\BaseRequest;

class JackpotTypeRequest extends BaseRequest
{
    public function authorize() : bool
    {
        return true;
    }

    public function messages() : array
    {
        return [
            'game_id.required' => 'El juego es requerido.',
            'game_id.exists' => 'El juego seleccionado no existe.',
            'currency_id.required' => 'La moneda es requerida.',
            'currency_id.exists' => 'La moneda seleccionada no existe.',
            'code.required' => 'El código es requerido.',
            'code.regex' => 'El código solo puede contener letras, números y guiones bajos.',
            'label.required' => 'La etiqueta es requerida.',
            'award_max_balls.min' => 'Las bolas máximas deben ser al menos 1.',
            'award_max_balls.max' => 'Las bolas máximas no pueden superar 90.',
            'periodicity.in' => 'La periodicidad seleccionada no es válida.',
        ];
    }

    public function rules() : array
    {
        return [
            'game_id' => ['required', 'exists:games,id'],
            'currency_id' => ['required', 'exists:currencies,id'],
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_]+$/'],
            'label' => ['required', 'string', 'max:50'],
            'periodicity' => ['nullable', 'in:PER_ROOM,WEEKLY,BIWEEKLY,MONTHLY'],
            'award_max_balls' => ['nullable', 'integer', 'min:1', 'max:90'],
            'status' => ['nullable', 'in:ACTIVE,INACTIVE'],
        ];
    }
}
