<?php

namespace App\Http\Resources;

use App\Models\Archivo;
use App\Support\Fecha;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Archivo */
class ArchivoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'mime' => $this->mime,
            'tamano' => $this->tamano,
            'nombreOriginal' => $this->nombre_original,
            'publico' => $this->publico,
            'url' => "/api/v1/archivos/{$this->id}",
            'creadoEn' => Fecha::iso($this->creado_en),
        ];
    }
}
