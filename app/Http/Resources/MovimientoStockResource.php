<?php

namespace App\Http\Resources;

use App\Models\MovimientoStock;
use App\Support\Fecha;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin MovimientoStock */
class MovimientoStockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'productoId' => $this->producto_id,
            'delta' => $this->delta,
            'stockResultante' => $this->stock_resultante,
            'motivo' => $this->motivo,
            'referencia' => $this->referencia,
            'usuarioId' => $this->usuario_id,
            'creadoEn' => Fecha::iso($this->creado_en),
        ];
    }
}
