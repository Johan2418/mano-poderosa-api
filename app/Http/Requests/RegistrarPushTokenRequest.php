<?php

namespace App\Http\Requests;

use App\Support\TokenExpo;
use Illuminate\Foundation\Http\FormRequest;

/** Registro del token Expo del dispositivo. */
class RegistrarPushTokenRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'token' => ['bail', 'required', 'string', 'min:10', 'max:300', TokenExpo::regla('El token')],
            'plataforma' => ['bail', 'sometimes', 'string', 'in:android,ios,web'],
        ];
    }

    public function messages(): array
    {
        return [
            'token.required' => 'El token es obligatorio.',
            'token.string' => 'Token no válido.',
            'token.min' => 'Token no válido.',
            'token.max' => 'El token no puede superar 300 caracteres.',
            'plataforma.string' => 'La plataforma debe ser android, ios o web.',
            'plataforma.in' => 'La plataforma debe ser android, ios o web.',
        ];
    }
}
