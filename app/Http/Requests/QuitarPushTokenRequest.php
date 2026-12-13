<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Baja del token Expo del dispositivo (al cerrar sesión). */
class QuitarPushTokenRequest extends FormRequest
{
    public function rules(): array
    {
        return ['token' => ['bail', 'required', 'string', 'max:300']];
    }

    public function messages(): array
    {
        return [
            'token.required' => 'El token es obligatorio.',
            'token.string' => 'El token es obligatorio.',
            'token.max' => 'El token no puede superar 300 caracteres.',
        ];
    }
}
