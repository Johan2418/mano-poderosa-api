<?php

namespace App\Services;

use App\Support\Dinero;
use App\Support\Fecha;
use App\Support\ReglasReserva;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Resumen diario para el Inicio del administrador, en días de la tienda.
 *
 * pedidos: reservas creadas ese día. entregados y ventas: reservas entregadas ese día y la suma de
 * sus ítems (el total de la venta, cualquiera haya sido la forma de pago). Los montos se suman en centavos.
 */
class EstadisticasServicio
{
    /** @return array{dias: list<array{fecha: string, pedidos: int, entregados: int, ventas: float|int}>, totales: array{pedidos: int, entregados: int, ventas: float|int}} */
    public function resumen(int $dias): array
    {
        $hoy = Fecha::enTienda()->startOfDay();
        $desde = $hoy->subDays($dias - 1);
        $hasta = $hoy->addDay();
        $zona = Fecha::zonaTienda();

        $pedidos = DB::table('reservas')
            ->selectRaw("to_char(creada_en AT TIME ZONE ?, 'YYYY-MM-DD') AS fecha, count(*) AS cantidad", [$zona])
            ->where('creada_en', '>=', $this->instante($desde))
            ->where('creada_en', '<', $this->instante($hasta))
            ->groupBy('fecha')
            ->pluck('cantidad', 'fecha');

        $ventas = DB::table('reservas as r')
            ->leftJoin('reserva_items as i', 'i.reserva_id', '=', 'r.id')
            ->selectRaw("to_char(r.entregada_en AT TIME ZONE ?, 'YYYY-MM-DD') AS fecha", [$zona])
            ->selectRaw('count(DISTINCT r.id) AS entregados, coalesce(sum(i.precio * i.cantidad), 0) AS total')
            ->where('r.estado', ReglasReserva::ENTREGADA)
            ->where('r.entregada_en', '>=', $this->instante($desde))
            ->where('r.entregada_en', '<', $this->instante($hasta))
            ->groupBy('fecha')
            ->get()->keyBy('fecha');

        $resultado = [];
        $totales = ['pedidos' => 0, 'entregados' => 0, 'centavos' => 0];
        for ($dia = $desde; $dia->lt($hasta); $dia = $dia->addDay()) {
            $fecha = $dia->toDateString();
            $fila = [
                'pedidos' => (int) ($pedidos[$fecha] ?? 0),
                'entregados' => (int) ($ventas[$fecha]->entregados ?? 0),
                'centavos' => Dinero::centavos($ventas[$fecha]->total ?? 0),
            ];
            foreach ($fila as $clave => $valor) {
                $totales[$clave] += $valor;
            }
            $resultado[] = ['fecha' => $fecha] + $this->conVentas($fila);
        }

        return ['dias' => $resultado, 'totales' => $this->conVentas($totales)];
    }

    /** @param array{pedidos: int, entregados: int, centavos: int} $fila */
    private function conVentas(array $fila): array
    {
        return ['pedidos' => $fila['pedidos'], 'entregados' => $fila['entregados'], 'ventas' => Dinero::numero($fila['centavos'])];
    }

    /** Con su desfase: el query builder quitaría la zona de un objeto fecha. */
    private function instante(CarbonImmutable $momento): string
    {
        return $momento->format('Y-m-d H:i:sP');
    }
}
