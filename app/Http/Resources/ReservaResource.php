<?php

namespace App\Http\Resources;

use App\Models\Reserva;
use App\Models\ReservaItem;
use App\Support\Dinero;
use App\Support\Fecha;
use App\Support\ReglasReserva;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Reserva con `cliente` e `items` cargados.
 *
 * @mixin Reserva
 */
class ReservaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'clienteId' => $this->cliente_id,
            'cliente' => [
                'id' => $this->cliente_id,
                'nombre' => $this->cliente->nombre,
                'telefono' => $this->cliente->telefono,
            ],
            'estado' => $this->estado,
            // Solo lo ve el cliente dueño: el administrador debe pedírselo. Para él la clave no existe.
            'codigo' => $this->when($request->user()?->rol === 'cliente', fn () => $this->codigo),
            'nota' => $this->nota,
            'horaRetiro' => Fecha::iso($this->hora_retiro),
            'venceEn' => Fecha::iso($this->vence_en),
            'items' => $this->items->map(fn (ReservaItem $item) => [
                'productoId' => $item->producto_id,
                'nombre' => $item->nombre,
                'precio' => $item->precio,
                'cantidad' => $item->cantidad,
                'subtotal' => Dinero::numero(ReglasReserva::totalEnCentavos([$item])),
            ])->all(),
            'total' => Dinero::numero(ReglasReserva::totalEnCentavos($this->items)),
            'formaPago' => $this->forma_pago,
            'montoPagado' => $this->monto_pagado,
            'comprobanteArchivoId' => $this->comprobante_archivo_id,
            'entregadaEn' => Fecha::iso($this->entregada_en),
            'creadaEn' => Fecha::iso($this->creada_en),
            'actualizadaEn' => Fecha::iso($this->actualizada_en),
        ];
    }
}
