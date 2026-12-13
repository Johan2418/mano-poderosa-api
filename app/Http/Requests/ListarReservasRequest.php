<?php

namespace App\Http\Requests;

use App\Services\StockServicio;
use App\Support\ReglasReserva;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarReservasRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'estado' => ['sometimes', 'bail', 'required', 'string', Rule::in(ReglasReserva::ESTADOS)],
            'clienteId' => ['sometimes', 'bail', 'required', 'integer', 'min:1', 'max:'.StockServicio::MAXIMO],
        ];
    }

    public function messages(): array
    {
        return [
            'estado.*' => 'El estado no es válido.',
            'clienteId.*' => 'El cliente no es válido.',
        ];
    }

    public function estado(): ?string
    {
        return $this->validated('estado');
    }

    public function clienteId(): ?int
    {
        $id = $this->validated('clienteId');

        return $id === null ? null : (int) $id;
    }
}
