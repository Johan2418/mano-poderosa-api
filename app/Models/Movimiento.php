<?php

namespace App\Models;

use App\Models\Concerns\ConFechasPrecisas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Libro de solo inserción: la base rechaza UPDATE y DELETE. */
class Movimiento extends Model
{
    use ConFechasPrecisas;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = null;

    protected $table = 'movimientos';

    protected $fillable = ['cliente_id', 'tipo', 'monto', 'origen', 'referencia', 'descripcion', 'creado_por'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }
}
