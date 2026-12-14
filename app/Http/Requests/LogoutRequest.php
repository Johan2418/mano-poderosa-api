<?php

namespace App\Http\Requests;

use App\Support\TokenExpo;
use Illuminate\Foundation\Http\FormRequest;

/** Cierre de sesión; opcionalmente indica el token Expo del dispositivo para dejar de avisarle. */
class LogoutRequest extends FormRequest
{
    public function rules(): array
    {
        return ['pushToken' => ['bail', 'nullable', 'string', 'max:300', TokenExpo::regla('El token de notificaciones')]];
    }

    public function messages(): array
    {
        return [
            'pushToken.string' => 'El token de notificaciones debe ser un texto.',
            'pushToken.max' => 'El token de notificaciones no puede superar 300 caracteres.',
        ];
    }
}
