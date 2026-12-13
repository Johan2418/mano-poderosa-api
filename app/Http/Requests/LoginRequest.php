<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'correo' => ['bail', 'required', 'string'],
            'clave' => ['bail', 'required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'correo.required' => 'El correo es obligatorio.',
            'correo.string' => 'El correo es obligatorio.',
            'clave.required' => 'La clave es obligatoria.',
            'clave.string' => 'La clave es obligatoria.',
        ];
    }
}
