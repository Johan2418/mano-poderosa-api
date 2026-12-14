<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EstadisticasRequest extends FormRequest
{
    public const DIAS_POR_DEFECTO = 7;

    public const DIAS_MAXIMO = 31;

    public function rules(): array
    {
        return ['dias' => ['sometimes', 'bail', 'required', 'integer', 'min:1', 'max:'.self::DIAS_MAXIMO]];
    }

    public function messages(): array
    {
        return ['dias.*' => 'dias debe ser un número entero entre 1 y '.self::DIAS_MAXIMO.'.'];
    }

    public function dias(): int
    {
        return (int) ($this->validated('dias') ?? self::DIAS_POR_DEFECTO);
    }
}
