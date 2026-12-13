<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ContarProductoRequest extends FormRequest
{
    public function rules(): array
    {
        return ['stock' => ['bail', 'required', 'integer', 'min:0', 'max:2147483647']];
    }

    public function messages(): array
    {
        return [
            'stock.required' => 'El stock debe ser un número entero.',
            'stock.integer' => 'El stock debe ser un número entero.',
            'stock.min' => 'El stock no puede ser negativo.',
            'stock.max' => 'El stock no puede superar 2147483647.',
        ];
    }
}
