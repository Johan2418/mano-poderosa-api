<?php

namespace App\Models;

use App\Models\Concerns\ConFechasPrecisas;
use Database\Factories\UsuarioFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Usuario extends Authenticatable
{
    /** @use HasFactory<UsuarioFactory> */
    use ConFechasPrecisas, HasApiTokens, HasFactory;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = null;

    protected $table = 'usuarios';

    protected $fillable = ['correo', 'clave_hash', 'nombre', 'rol'];

    protected $hidden = ['clave_hash'];

    public function getAuthPasswordName(): string
    {
        return 'clave_hash';
    }

    public function cliente(): HasOne
    {
        return $this->hasOne(Cliente::class, 'usuario_id');
    }
}
