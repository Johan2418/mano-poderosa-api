<?php

namespace App\Models;

use App\Models\Concerns\ConFechasPrecisas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Archivo extends Model
{
    use ConFechasPrecisas;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = null;

    protected $table = 'archivos';

    protected $fillable = ['mime', 'tamano', 'nombre_original', 'datos', 'propietario_id', 'publico'];

    /** El contenido binario nunca se serializa. */
    protected $hidden = ['datos'];

    /** Todas las columnas menos `datos`, para relaciones y listados. */
    public const COLUMNAS_SIN_DATOS = ['id', 'mime', 'tamano', 'nombre_original', 'propietario_id', 'publico', 'creado_en'];

    /**
     * Por defecto no se lee `datos`. Para obtenerlo: `withoutGlobalScopes()`
     * o un `select` explícito que lo incluya.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('sin_datos', function (Builder $consulta) {
            if ($consulta->getQuery()->columns === null) {
                // Con prefijo de tabla, para que los joins no vuelvan ambiguas las columnas.
                $consulta->select($consulta->getModel()->qualifyColumns(self::COLUMNAS_SIN_DATOS));
            }
        });
    }

    /** Ruta pública de descarga. */
    public function url(): string
    {
        return "/api/v1/archivos/{$this->id}";
    }
}
