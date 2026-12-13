<?php

namespace App\Models;

use App\Models\Concerns\ConFechasPrecisas;
use Illuminate\Database\Eloquent\Model;

class MovimientoStock extends Model
{
    use ConFechasPrecisas;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = null;

    protected $table = 'movimientos_stock';

    protected $fillable = ['producto_id', 'delta', 'stock_resultante', 'motivo', 'referencia', 'usuario_id'];
}
