<?php

namespace App\Exceptions;

use RuntimeException;

/** Error de negocio con el formato { error: { codigo, mensaje, detalles? } }. */
class ErrorApp extends RuntimeException
{
    public function __construct(
        public readonly int $estado,
        public readonly string $codigo,
        string $mensaje,
        public readonly mixed $detalles = null,
    ) {
        parent::__construct($mensaje);
    }

    public static function conflicto(string $codigo, string $mensaje, mixed $detalles = null): self
    {
        return new self(409, $codigo, $mensaje, $detalles);
    }

    public static function noEncontrado(string $mensaje): self
    {
        return new self(404, 'NO_ENCONTRADO', $mensaje);
    }

    public static function prohibido(string $mensaje): self
    {
        return new self(403, 'PROHIBIDO', $mensaje);
    }

    public static function noAutenticado(string $mensaje): self
    {
        return new self(401, 'NO_AUTENTICADO', $mensaje);
    }

    public static function validacion(string $mensaje, mixed $detalles = null, string $codigo = 'VALIDACION'): self
    {
        return new self(400, $codigo, $mensaje, $detalles);
    }
}
