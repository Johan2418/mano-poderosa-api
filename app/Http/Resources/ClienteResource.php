<?php

namespace App\Http\Resources;

use App\Models\Cliente;
use App\Support\Fecha;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Cliente leído con `Cliente::conDeuda()`. Incluye los movimientos solo si la relación está cargada.
 *
 * @mixin Cliente
 */
class ClienteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'telefono' => $this->telefono,
            'correo' => $this->getAttribute('correo'),
            'tieneCuenta' => $this->usuario_id !== null,
            'usuarioId' => $this->usuario_id,
            'limitePersonalizado' => $this->limite_credito,
            'limiteCredito' => $this->limiteEfectivo(),
            'deuda' => $this->deuda(),
            'creadoEn' => Fecha::iso($this->creado_en),
            'movimientos' => MovimientoResource::collection($this->whenLoaded('movimientos')),
        ];
    }
}
