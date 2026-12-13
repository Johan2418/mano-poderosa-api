<?php

namespace App\Support;

class Telefono
{
    /** Deja solo los dígitos del teléfono. */
    public static function normalizar(?string $telefono): string
    {
        return preg_replace('/\D/', '', $telefono ?? '');
    }
}
