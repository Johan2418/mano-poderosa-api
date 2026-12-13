<?php

namespace App\Models;

use App\Models\Concerns\ConFechasPrecisas;
use Database\Factories\ProductoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Producto extends Model
{
    /** @use HasFactory<ProductoFactory> */
    use ConFechasPrecisas, HasFactory;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = 'actualizado_en';

    protected $table = 'productos';

    protected $fillable = ['nombre', 'precio', 'stock', 'imagen_url', 'latitud', 'longitud', 'precision', 'activo'];
}
