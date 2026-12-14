<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** La clave nueva sigue las reglas del registro y debe ser distinta de la actual. */
class CambiarClaveRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'claveActual' => ['bail', 'required', 'string', 'max:200'],
            'claveNueva' => ['bail', 'required', 'string', 'min:6', 'max:200', 'different:claveActual'],
        ];
    }

    public function messages(): array
    {
        return [
            'claveActual.required' => 'La clave actual es obligatoria.',
            'claveActual.string' => 'La clave actual es obligatoria.',
            'claveActual.max' => 'La clave actual no puede superar 200 caracteres.',
            // Los mismos textos que el registro.
            'claveNueva.required' => 'La clave debe tener al menos 6 caracteres.',
            'claveNueva.string' => 'La clave debe tener al menos 6 caracteres.',
            'claveNueva.min' => 'La clave debe tener al menos 6 caracteres.',
            'claveNueva.max' => 'La clave no puede superar 200 caracteres.',
            'claveNueva.different' => 'La clave nueva debe ser distinta de la actual.',
        ];
    }
}
