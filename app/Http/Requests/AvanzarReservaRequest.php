<?php

namespace App\Http\Requests;

use App\Support\ReglasReserva;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AvanzarReservaRequest extends FormRequest
{
    public function rules(): array
    {
        return ['estado' => ['sometimes', 'bail', 'required', 'string', Rule::in(ReglasReserva::ESTADOS)]];
    }

    public function messages(): array
    {
        return ['estado.*' => 'El estado no es válido.'];
    }

    /** Destino que el administrador espera; null si no lo indicó. */
    public function estado(): ?string
    {
        return $this->validated('estado');
    }
}
