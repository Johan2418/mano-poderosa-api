<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListarClientesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'busqueda' => [
                'bail', 'nullable', 'string', 'max:100',
                // Un texto que no es UTF-8 válido haría fallar la consulta en PostgreSQL.
                fn ($campo, $valor, $fallar) => mb_check_encoding($valor, 'UTF-8') ? null : $fallar('La búsqueda no es un texto válido.'),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'busqueda.string' => 'La búsqueda debe ser un texto.',
            'busqueda.max' => 'La búsqueda no puede superar 100 caracteres.',
        ];
    }

    public function busqueda(): ?string
    {
        return $this->validated('busqueda');
    }
}
