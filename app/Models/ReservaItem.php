<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReservaItem extends Model
{
    public $timestamps = false;

    protected $table = 'reserva_items';

    protected $fillable = ['reserva_id', 'producto_id', 'nombre', 'precio', 'cantidad'];

    protected function casts(): array
    {
        return ['precio' => 'float', 'cantidad' => 'integer'];
    }
}
