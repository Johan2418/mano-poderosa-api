<?php

namespace App\Support;

class Dinero
{
    /** Convierte un monto (texto de PostgreSQL, float o int) a centavos enteros. */
    public static function centavos(mixed $valor): int
    {
        return (int) round((float) $valor * 100);
    }

    public static function numero(int $centavos): float
    {
        return $centavos / 100;
    }
}
