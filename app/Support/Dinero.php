<?php

namespace App\Support;

class Dinero
{
    /** Mayor monto que acepta la API (y que cabe en NUMERIC(12,2)). */
    public const MAXIMO = 9999999999;

    /** Redondea a 2 decimales como `Math.round(n * 100) / 100` de Node. */
    public static function redondear(float $valor): float
    {
        return floor($valor * 100 + 0.5) / 100;
    }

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
