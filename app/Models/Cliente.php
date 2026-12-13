<?php

namespace App\Models;

use App\Models\Concerns\ConFechasPrecisas;
use App\Support\Dinero;
use Database\Factories\ClienteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

class Cliente extends Model
{
    /** @use HasFactory<ClienteFactory> */
    use ConFechasPrecisas, HasFactory;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = 'actualizado_en';

    protected $table = 'clientes';

    protected $fillable = ['nombre', 'telefono', 'limite_credito', 'usuario_id'];

    protected function casts(): array
    {
        return ['limite_credito' => 'float'];
    }

    /**
     * Agrega `correo` del usuario y `deuda_centavos` (suma exacta en PostgreSQL), en la misma consulta.
     * La deuda nunca se guarda: se calcula desde movimientos.
     */
    public function scopeConDeuda(Builder $consulta): Builder
    {
        $deudas = DB::table('movimientos')
            ->selectRaw('cliente_id, SUM('.Movimiento::SQL_EFECTO.') * 100 AS centavos')
            ->groupBy('cliente_id');

        return $consulta
            ->select('clientes.*', 'u.correo')
            ->selectRaw('COALESCE(d.centavos, 0)::bigint AS deuda_centavos')
            ->leftJoin('usuarios as u', 'u.id', '=', 'clientes.usuario_id')
            ->leftJoinSub($deudas, 'd', 'd.cliente_id', '=', 'clientes.id');
    }

    /** Límite propio o, si no tiene, el valor por defecto de la configuración. */
    public function limiteEfectivo(): float
    {
        return $this->limite_credito ?? (float) config('manodura.limite_credito_defecto');
    }

    /** Solo disponible si el cliente se leyó con `conDeuda()`. */
    public function deuda(): float
    {
        if (! array_key_exists('deuda_centavos', $this->attributes)) {
            throw new LogicException('El cliente se leyó sin conDeuda().');
        }

        return Dinero::numero((int) $this->attributes['deuda_centavos']);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(Movimiento::class, 'cliente_id');
    }

    public function reservas(): HasMany
    {
        return $this->hasMany(Reserva::class, 'cliente_id');
    }
}
