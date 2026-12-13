<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RechazarPagoRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'motivo' => ['bail', 'required', 'string', 'min:3', 'max:300'],
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'El motivo es obligatorio.',
            'motivo.string' => 'El motivo debe ser un texto.',
            'motivo.min' => 'El motivo es obligatorio.',
            'motivo.max' => 'El motivo no puede superar 300 caracteres.',
        ];
    }

    public function motivo(): string
    {
        return $this->validated('motivo');
    }
}
