<?php

namespace App\Models\Concerns;

/** Guarda las fechas con milisegundos y desfase (las columnas son timestamptz(3)). */
trait ConFechasPrecisas
{
    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s.vP';
    }
}
