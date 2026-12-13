<?php

namespace App\Support;

use Error;
use Exception;
use PDOException;
use ReflectionProperty;
use Throwable;

/** Quita de los errores de PostgreSQL los datos de las filas, antes de escribirlos en el registro. */
final class ErrorBaseDatos
{
    /** Clases de SQLSTATE cuyo detalle repite valores: datos inválidos (22) y restricciones (23). */
    private const CLASES_CON_VALORES = ['22', '23'];

    /**
     * Deja solo la primera línea del mensaje del servidor (error y nombre de la restricción). Las
     * siguientes (DETAIL, CONTEXT) incluyen la clave repetida o la fila completa.
     *
     * Modifica la misma excepción, y las que la envuelven, para conservar su traza y su tipo.
     */
    public static function ocultarValores(Throwable $e): Throwable
    {
        $cadena = [];
        for ($actual = $e; $actual; $actual = $actual->getPrevious()) {
            $cadena[] = $actual;
        }

        $origen = end($cadena);
        if (! $origen instanceof PDOException
            || ! in_array(substr((string) ($origen->errorInfo[0] ?? ''), 0, 2), self::CLASES_CON_VALORES, true)) {
            return $e;
        }

        $completo = $origen->getMessage();
        $breve = rtrim(strtok($completo, "\n"));
        foreach ($cadena as $actual) {
            $mensaje = new ReflectionProperty($actual instanceof Exception ? Exception::class : Error::class, 'message');
            $mensaje->setValue($actual, str_replace($completo, $breve, $actual->getMessage()));
        }

        return $e;
    }
}
