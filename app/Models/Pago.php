<?php

namespace App\Models;

use App\Models\Concerns\ConFechasPrecisas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pago extends Model
{
    use ConFechasPrecisas;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = 'actualizado_en';

    protected $table = 'pagos';

    protected $fillable = ['cliente_id', 'monto', 'archivo_id', 'estado', 'nota', 'motivo_rechazo', 'revisado_por', 'revisado_en'];

    protected function casts(): array
    {
        return ['revisado_en' => 'datetime'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    public function archivo(): BelongsTo
    {
        return $this->belongsTo(Archivo::class, 'archivo_id');
    }
}
