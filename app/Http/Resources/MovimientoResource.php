<?php

namespace App\Http\Resources;

use App\Models\Movimiento;
use App\Support\Fecha;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Movimiento */
class MovimientoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'clienteId' => $this->cliente_id,
            'tipo' => $this->tipo,
            'monto' => $this->monto,
            // Negativo para el pago: así se puede sumar la lista tal cual.
            'efecto' => $this->efecto(),
            'origen' => $this->origen,
            'referencia' => $this->referencia,
            'descripcion' => $this->descripcion,
            'creadoPor' => $this->creado_por,
            'creadoEn' => Fecha::iso($this->creado_en),
        ];
    }
}
