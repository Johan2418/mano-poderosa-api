<?php

namespace App\Http\Requests;

use App\Support\Telefono;
use Illuminate\Foundation\Http\FormRequest;

/** Cliente de mostrador (sin cuenta en la app). */
class CrearClienteRequest extends FormRequest
{
    use ValidaLimiteCredito;

    public function rules(): array
    {
        return [
            'nombre' => ['bail', 'required', 'string', 'min:2', 'max:120'],
            'telefono' => [
                'bail', 'required', 'string',
                fn ($campo, $valor, $fallar) => $this->digitos($valor) < 7
                    ? $fallar('El teléfono debe tener al menos 7 dígitos.') : null,
                fn ($campo, $valor, $fallar) => $this->digitos($valor) > 15
                    ? $fallar('El teléfono no puede tener más de 15 dígitos.') : null,
            ],
            'limiteCredito' => $this->reglasLimite(['sometimes']),
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre es obligatorio.',
            'nombre.string' => 'El nombre es obligatorio.',
            'nombre.min' => 'El nombre es obligatorio.',
            'nombre.max' => 'El nombre no puede superar 120 caracteres.',
            'telefono.required' => 'El teléfono debe tener al menos 7 dígitos.',
            'telefono.string' => 'El teléfono debe tener al menos 7 dígitos.',
        ] + $this->mensajesLimite();
    }

    /** Límite ya redondeado; null si no se envió o se envió null. */
    public function limite(): ?float
    {
        return $this->limiteRedondeado();
    }

    private function digitos(string $telefono): int
    {
        return strlen(Telefono::normalizar($telefono));
    }
}
