<?php

namespace App\Http\Resources;

use App\Models\Pago;
use App\Support\Fecha;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pago con `cliente` cargado.
 *
 * @mixin Pago
 */
class PagoResource extends JsonResource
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
            'monto' => (float) $this->monto,
            'estado' => $this->estado,
            'nota' => $this->nota,
            'motivoRechazo' => $this->motivo_rechazo,
            'archivoId' => $this->archivo_id,
            'archivoUrl' => "/api/v1/archivos/{$this->archivo_id}",
            'revisadoPor' => $this->revisado_por,
            'revisadoEn' => Fecha::iso($this->revisado_en),
            'creadoEn' => Fecha::iso($this->creado_en),
        ];
    }
}
