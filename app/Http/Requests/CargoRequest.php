<?php

namespace App\Http\Requests;

use App\Support\Dinero;
use Illuminate\Foundation\Http\FormRequest;

/** Cargo directo (venta fiada en mostrador). */
class CargoRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'monto' => ['bail', 'required', 'numeric', function ($campo, $valor, $fallar) {
                $numero = (float) $valor;
                if ($numero > Dinero::MAXIMO) {
                    $fallar('El monto no puede superar '.Dinero::MAXIMO.'.');
                } elseif (Dinero::redondear($numero) <= 0) {
                    $fallar('Debe ser mayor que 0.');
                }
            }],
            'descripcion' => ['bail', 'nullable', 'string', 'max:300'],
        ];
    }

    public function messages(): array
    {
        return [
            'monto.required' => 'El monto es obligatorio.',
            'monto.numeric' => 'El monto debe ser un número.',
            'descripcion.string' => 'La descripción debe ser un texto.',
            'descripcion.max' => 'La descripción no puede superar 300 caracteres.',
        ];
    }

    public function monto(): float
    {
        return Dinero::redondear((float) $this->validated('monto'));
    }

    public function descripcion(): ?string
    {
        return $this->validated('descripcion');
    }
}
