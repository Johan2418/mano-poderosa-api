<?php

namespace App\Models;

use App\Models\Concerns\ConFechasPrecisas;
use Database\Factories\ReservaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reserva extends Model
{
    /** @use HasFactory<ReservaFactory> */
    use ConFechasPrecisas, HasFactory;

    const CREATED_AT = 'creada_en';

    const UPDATED_AT = 'actualizada_en';

    protected $table = 'reservas';

    protected $fillable = [
        'cliente_id', 'estado', 'codigo', 'nota', 'hora_retiro', 'vence_en', 'forma_pago', 'monto_pagado',
        'comprobante_archivo_id', 'entregada_por', 'entregada_en', 'cancelada_por',
        'clave_idempotencia', 'aviso_vencimiento_en',
    ];

    protected function casts(): array
    {
        return [
            'hora_retiro' => 'datetime',
            'vence_en' => 'datetime',
            'entregada_en' => 'datetime',
            'aviso_vencimiento_en' => 'datetime',
            'monto_pagado' => 'float',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReservaItem::class, 'reserva_id')->orderBy('id');
    }
}
