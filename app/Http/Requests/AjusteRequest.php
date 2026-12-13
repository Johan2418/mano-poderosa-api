<?php

namespace App\Http\Requests;

use App\Support\Dinero;
use Illuminate\Foundation\Http\FormRequest;

/** Corrección con signo: + sube la deuda, − la baja. */
class AjusteRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'monto' => ['bail', 'required', 'numeric', function ($campo, $valor, $fallar) {
                $numero = (float) $valor;
                if (abs($numero) > Dinero::MAXIMO) {
                    $fallar('El monto debe estar entre -'.Dinero::MAXIMO.' y '.Dinero::MAXIMO.'.');
                } elseif (Dinero::redondear($numero) == 0) {
                    $fallar('El ajuste no puede ser 0.');
                }
            }],
            'descripcion' => ['bail', 'required', 'string', 'min:3', 'max:300'],
        ];
    }

    public function messages(): array
    {
        return [
            'monto.required' => 'El monto es obligatorio.',
            'monto.numeric' => 'El monto debe ser un número.',
            'descripcion.required' => 'La descripción es obligatoria.',
            'descripcion.string' => 'La descripción es obligatoria.',
            'descripcion.min' => 'La descripción es obligatoria.',
            'descripcion.max' => 'La descripción no puede superar 300 caracteres.',
        ];
    }

    public function monto(): float
    {
        return Dinero::redondear((float) $this->validated('monto'));
    }

    public function descripcion(): string
    {
        return $this->validated('descripcion');
    }
}
