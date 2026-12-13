<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class Fecha
{
    /** ISO 8601 en UTC con milisegundos, como `Date.toISOString()` de Node. */
    public static function iso(?CarbonInterface $fecha): ?string
    {
        if ($fecha === null) {
            return null;
        }

        return CarbonImmutable::instance($fecha)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
