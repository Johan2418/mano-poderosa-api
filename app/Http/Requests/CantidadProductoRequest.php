<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Cantidad que entra (reposición) o sale (salida) del stock. */
class CantidadProductoRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'cantidad' => ['bail', 'required', 'integer', 'min:1', 'max:2147483647'],
            'nota' => ['bail', 'nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'cantidad.required' => 'La cantidad debe ser mayor que 0.',
            'cantidad.integer' => 'La cantidad debe ser un número entero.',
            'cantidad.min' => 'La cantidad debe ser mayor que 0.',
            'cantidad.max' => 'La cantidad no puede superar 2147483647.',
            'nota.string' => 'La nota debe ser un texto.',
            'nota.max' => 'La nota no puede superar 200 caracteres.',
        ];
    }
}
