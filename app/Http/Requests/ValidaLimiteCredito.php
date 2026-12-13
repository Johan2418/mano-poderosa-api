<?php

namespace App\Http\Requests;

use App\Support\Dinero;

/** Regla del límite de crédito: número entre 0 y el máximo, o null (vuelve al valor por defecto). */
trait ValidaLimiteCredito
{
    /** @param list<string> $previas */
    protected function reglasLimite(array $previas): array
    {
        return [...$previas, 'bail', 'nullable', 'numeric', function ($campo, $valor, $fallar) {
            $numero = (float) $valor;
            if ($numero < 0) {
                $fallar('El límite de crédito no puede ser negativo.');
            } elseif ($numero > Dinero::MAXIMO) {
                $fallar('El límite de crédito no puede superar '.Dinero::MAXIMO.'.');
            }
        }];
    }

    protected function mensajesLimite(): array
    {
        return [
            'limiteCredito.numeric' => 'El límite de crédito debe ser un número.',
            'limiteCredito.present' => 'El límite de crédito es obligatorio (o null para el valor por defecto).',
        ];
    }

    protected function limiteRedondeado(): ?float
    {
        $limite = $this->validated('limiteCredito');

        return $limite === null ? null : Dinero::redondear((float) $limite);
    }
}
