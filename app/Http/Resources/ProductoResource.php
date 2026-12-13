<?php

namespace App\Http\Resources;

use App\Models\Producto;
use App\Support\Fecha;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Producto */
class ProductoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'codigoBarras' => $this->codigo_barras,
            'precio' => $this->precio,
            'stock' => $this->stock,
            'imagenUrl' => $this->imagen_url,
            'latitud' => $this->latitud,
            'longitud' => $this->longitud,
            'precision' => $this->precision,
            'activo' => $this->activo,
            'creadoEn' => Fecha::iso($this->creado_en),
            'actualizadoEn' => Fecha::iso($this->actualizado_en),
        ];
    }
}
