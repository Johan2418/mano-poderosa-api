<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LimiteCreditoRequest extends FormRequest
{
    use ValidaLimiteCredito;

    public function rules(): array
    {
        return ['limiteCredito' => $this->reglasLimite(['present'])];
    }

    public function messages(): array
    {
        return $this->mensajesLimite();
    }

    /** Límite ya redondeado; null vuelve al valor por defecto. */
    public function limite(): ?float
    {
        return $this->limiteRedondeado();
    }
}
