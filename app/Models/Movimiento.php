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

    /** Efecto sobre la deuda: el pago resta; el cargo y el ajuste (con signo) suman. */
    public const SQL_EFECTO = "CASE tipo WHEN 'pago' THEN -monto ELSE monto END";

    protected $fillable = ['cliente_id', 'tipo', 'monto', 'origen', 'referencia', 'descripcion', 'creado_por'];

    protected function casts(): array
    {
        return ['monto' => 'float'];
    }

    public function efecto(): float
    {
        return $this->tipo === 'pago' ? -$this->monto : $this->monto;
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }
}
