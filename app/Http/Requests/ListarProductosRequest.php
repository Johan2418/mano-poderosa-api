<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListarProductosRequest extends FormRequest
{
    public function rules(): array
    {
        return ['incluirInactivos' => ['sometimes', 'bail', 'required', 'in:true,false']];
    }

    public function messages(): array
    {
        return ['incluirInactivos.*' => 'incluirInactivos debe ser "true" o "false".'];
    }

    public function incluirInactivos(): bool
    {
        return $this->validated('incluirInactivos') === 'true';
    }
}
