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

    /** Zona horaria de la tienda (config `TIENDA_ZONA_HORARIA`). */
    public static function zonaTienda(): string
    {
        return (string) config('manodura.tienda_zona_horaria');
    }

    /** El momento indicado (o el actual) en la hora local de la tienda. */
    public static function enTienda(?CarbonInterface $momento = null): CarbonImmutable
    {
        return CarbonImmutable::instance($momento ?? now())->setTimezone(self::zonaTienda());
    }

    /** "Hoy" en la tienda, como Y-m-d: a las 21:00 de Guayaquil en UTC ya es mañana, pero aquí no. */
    public static function hoyEnTienda(): string
    {
        return self::enTienda()->toDateString();
    }

    /** Días desde hoy (en la tienda) hasta la fecha; negativo si ya pasó. */
    public static function diasDesdeHoy(?CarbonInterface $fecha): ?int
    {
        if ($fecha === null) {
            return null;
        }
        // Ambas como medianoche UTC: la resta no depende de horarios de verano.
        $hoy = CarbonImmutable::parse(self::hoyEnTienda(), 'UTC');
        $dia = CarbonImmutable::parse($fecha->format('Y-m-d'), 'UTC');

        return (int) round($hoy->diffInDays($dia, false));
    }
}
