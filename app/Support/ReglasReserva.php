<?php

namespace App\Support;

use Closure;
use InvalidArgumentException;

/** Reglas puras de las reservas (sin base de datos ni HTTP). Los estados son los de la app móvil. */
class ReglasReserva
{
    public const PENDIENTE = 'Pendiente';

    public const EN_PREPARACION = 'En preparación';

    public const LISTA = 'Lista para retirar';

    public const ENTREGADA = 'Entregada';

    public const CANCELADA = 'Cancelada';

    public const VENCIDA = 'Vencida';

    public const ESTADOS = [
        self::PENDIENTE, self::EN_PREPARACION, self::LISTA, self::ENTREGADA, self::CANCELADA, self::VENCIDA,
    ];

    /** Estados que ocupan su código de retiro y mantienen el stock apartado. */
    public const ACTIVOS = [self::PENDIENTE, self::EN_PREPARACION, self::LISTA];

    /** El cliente puede cancelar antes de que el pedido esté listo. */
    public const CANCELABLES_POR_CLIENTE = [self::PENDIENTE, self::EN_PREPARACION];

    /** Único paso que el administrador puede avanzar desde cada estado (Entregada requiere /entregar). */
    public const SIGUIENTE = [
        self::PENDIENTE => self::EN_PREPARACION,
        self::EN_PREPARACION => self::LISTA,
    ];

    /**
     * Une ítems repetidos del mismo producto y los ordena por id (orden fijo de bloqueo).
     *
     * @param  list<array{productoId: int, cantidad: int}>  $items
     * @return list<array{productoId: int, cantidad: int}>
     */
    public static function agruparItems(array $items): array
    {
        $cantidades = self::cantidades($items);
        ksort($cantidades);

        return array_map(
            fn ($productoId, $cantidad) => ['productoId' => $productoId, 'cantidad' => $cantidad],
            array_keys($cantidades),
            $cantidades,
        );
    }

    /**
     * Diferencia por producto (nuevo − viejo), ordenada por id. Positivo = hay que apartar más stock;
     * negativo = hay que devolverlo. Los productos sin cambio no aparecen.
     *
     * @return array<int, int>
     */
    public static function calcularDiferencias(array $viejos, array $nuevos): array
    {
        $diferencias = self::cantidades($nuevos);
        foreach (self::cantidades($viejos) as $productoId => $cantidad) {
            $diferencias[$productoId] = ($diferencias[$productoId] ?? 0) - $cantidad;
        }
        ksort($diferencias);

        return array_filter($diferencias);
    }

    /** Total en centavos enteros. Acepta modelos o arreglos con `precio` y `cantidad`. */
    public static function totalEnCentavos(iterable $items): int
    {
        $total = 0;
        foreach ($items as $item) {
            $total += Dinero::centavos($item['precio']) * $item['cantidad'];
        }

        return $total;
    }

    /** Código de retiro de 4 dígitos con ceros a la izquierda ('0000'-'9999'). */
    public static function generarCodigo(?Closure $azar = null): string
    {
        return str_pad((string) ($azar ? $azar() : random_int(0, 9999)), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Montos que genera una entrega: siempre un cargo por el total; el pago depende de la forma elegida.
     *
     * @return array{cargo: float, pago: float}
     */
    public static function efectosDeEntrega(float $total, string $forma, ?float $pagado): array
    {
        return ['cargo' => $total, 'pago' => match ($forma) {
            'efectivo', 'transferencia' => $total,
            'credito' => 0.0,
            'parcial' => $pagado ?? throw new InvalidArgumentException('El pago parcial requiere un monto.'),
            default => throw new InvalidArgumentException("Forma de pago desconocida: {$forma}"),
        }];
    }

    /** @return array<int, int> Cantidad total por producto. */
    private static function cantidades(array $items): array
    {
        $cantidades = [];
        foreach ($items as ['productoId' => $productoId, 'cantidad' => $cantidad]) {
            $cantidades[$productoId] = ($cantidades[$productoId] ?? 0) + $cantidad;
        }

        return $cantidades;
    }
}
