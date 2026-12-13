<?php

namespace App\Http\Resources;

use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Usuario */
class UsuarioResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'correo' => $this->correo,
            'nombre' => $this->nombre,
            'rol' => $this->rol,
            // Los administradores no tienen cliente: no se consulta.
            'clienteId' => $this->rol === 'admin' ? null : $this->loadMissing('cliente')->cliente?->id,
        ];
    }
}
