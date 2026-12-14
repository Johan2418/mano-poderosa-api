<?php

namespace App\Http\Requests;

use App\Support\TokenExpo;
use Illuminate\Foundation\Http\FormRequest;

/** La clave nueva sigue las reglas del registro y debe ser distinta de la actual; pushToken, las del cierre de sesión. */
class CambiarClaveRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'claveActual' => ['bail', 'required', 'string', 'max:200'],
            'claveNueva' => ['bail', 'required', 'string', 'min:6', 'max:200', 'different:claveActual'],
            // El token Expo de este dispositivo: sus avisos se conservan; los de los demás se quitan.
            'pushToken' => ['bail', 'nullable', 'string', 'max:300', TokenExpo::regla('El token de notificaciones')],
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
            // Los mismos textos que el cierre de sesión.
            'pushToken.string' => 'El token de notificaciones debe ser un texto.',
            'pushToken.max' => 'El token de notificaciones no puede superar 300 caracteres.',
        ];
    }
}
