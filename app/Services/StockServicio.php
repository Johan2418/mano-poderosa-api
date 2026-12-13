<?php

namespace App\Services;

use App\Exceptions\ErrorApp;
use App\Models\MovimientoStock;
use App\Models\Producto;
use Illuminate\Support\Facades\DB;

/**
 * Cambios de stock con registro en movimientos_stock.
 *
 * Se llama siempre dentro de una transacción (reservas, inventario). El UPDATE es
 * condicional: el stock nunca queda negativo ni desborda el integer aunque haya
 * operaciones concurrentes.
 */
class StockServicio
{
    public const MAXIMO = 2147483647;

    public function aplicarDelta(
        int $productoId,
        int $delta,
        string $motivo,
        ?string $referencia,
        ?int $usuarioId,
        bool $exigirActivo = false,
    ): Producto {
        // Aritmética en numeric: ni el delta ni la suma pueden desbordar antes de comparar.
        $filas = DB::select(
            'UPDATE productos SET stock = (stock::numeric + ?::numeric)::integer, actualizado_en = now()
              WHERE id = ? AND stock::numeric + ?::numeric BETWEEN 0 AND '.self::MAXIMO
                .($exigirActivo ? ' AND activo' : '').' RETURNING *',
            [$delta, $productoId, $delta],
        );
        if ($filas === []) {
            $this->explicarFallo($productoId, $delta, $exigirActivo);
        }
        $producto = Producto::hydrate([(array) $filas[0]])->first();

        MovimientoStock::create([
            'producto_id' => $productoId,
            'delta' => $delta,
            'stock_resultante' => $producto->stock,
            'motivo' => $motivo,
            'referencia' => $referencia,
            'usuario_id' => $usuarioId,
        ]);

        return $producto;
    }

    private function explicarFallo(int $productoId, int $delta, bool $exigirActivo): never
    {
        $actual = Producto::find($productoId);
        if (! $actual) {
            throw ErrorApp::noEncontrado("El producto {$productoId} no existe.");
        }
        if ($exigirActivo && ! $actual->activo) {
            throw ErrorApp::conflicto('PRODUCTO_NO_DISPONIBLE', "El producto \"{$actual->nombre}\" no está disponible.", ['productoId' => $productoId]);
        }
        if ($delta > 0 && $actual->stock + $delta > self::MAXIMO) {
            throw ErrorApp::conflicto('CONFLICTO', "El stock de \"{$actual->nombre}\" no puede superar ".self::MAXIMO.' unidades.', [
                'productoId' => $productoId,
                'disponible' => $actual->stock,
                'maximo' => self::MAXIMO,
            ]);
        }
        throw ErrorApp::conflicto('STOCK_INSUFICIENTE', "No hay stock suficiente de \"{$actual->nombre}\".", [
            'productoId' => $productoId,
            'disponible' => $actual->stock,
            'solicitado' => -$delta,
        ]);
    }
}
