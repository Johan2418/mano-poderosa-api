<?php

namespace App\Support;

/** Formato del token push que entrega Expo (getExpoPushTokenAsync): ExponentPushToken[...] o ExpoPushToken[...]. */
class TokenExpo
{
    public const PATRON = '/^(?:Exponent|Expo)PushToken\[.+\]\z/s';

    public static function valido(mixed $token): bool
    {
        return is_string($token) && preg_match(self::PATRON, $token) === 1;
    }

    /** Regla de validación para un campo de token; el mensaje nombra el campo como se le indique. */
    public static function regla(string $nombre): \Closure
    {
        return fn (string $campo, mixed $valor, \Closure $fallar) => self::valido($valor)
            ? null
            : $fallar("{$nombre} no tiene el formato de Expo (ExponentPushToken[...]).");
    }
}
