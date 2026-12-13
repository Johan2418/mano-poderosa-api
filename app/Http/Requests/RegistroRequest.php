<?php

namespace App\Http\Requests;

use App\Support\Telefono;
use Illuminate\Foundation\Http\FormRequest;

class RegistroRequest extends FormRequest
{
    // Mismo patrón que valida el backend Node (zod).
    private const CORREO = "/^(?!\\.)(?!.*\\.\\.)([A-Za-z0-9_'+\\-\\.]*)[A-Za-z0-9_+-]@([A-Za-z0-9][A-Za-z0-9\\-]*\\.)+[A-Za-z]{2,}$/";

    public function rules(): array
    {
        return [
            'nombre' => ['bail', 'required', 'string', 'min:2', 'max:120'],
            'correo' => ['bail', 'required', 'string', 'regex:'.self::CORREO, 'max:200'],
            'clave' => ['bail', 'required', 'string', 'min:6', 'max:200'],
            'telefono' => [
                'bail', 'required', 'string',
                fn ($campo, $valor, $fallar) => $this->digitos($valor) < 7
                    ? $fallar('El teléfono debe tener al menos 7 dígitos.') : null,
                fn ($campo, $valor, $fallar) => $this->digitos($valor) > 15
                    ? $fallar('El teléfono no puede tener más de 15 dígitos.') : null,
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre es obligatorio.',
            'nombre.string' => 'El nombre es obligatorio.',
            'nombre.min' => 'El nombre es obligatorio.',
            'nombre.max' => 'El nombre no puede superar 120 caracteres.',
            'correo.required' => 'Correo no válido.',
            'correo.string' => 'Correo no válido.',
            'correo.regex' => 'Correo no válido.',
            'correo.max' => 'El correo no puede superar 200 caracteres.',
            'clave.required' => 'La clave debe tener al menos 6 caracteres.',
            'clave.string' => 'La clave debe tener al menos 6 caracteres.',
            'clave.min' => 'La clave debe tener al menos 6 caracteres.',
            'clave.max' => 'La clave no puede superar 200 caracteres.',
            'telefono.required' => 'El teléfono debe tener al menos 7 dígitos.',
            'telefono.string' => 'El teléfono debe tener al menos 7 dígitos.',
        ];
    }

    private function digitos(string $telefono): int
    {
        return strlen(Telefono::normalizar($telefono));
    }
}
