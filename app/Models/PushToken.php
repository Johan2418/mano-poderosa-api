<?php

namespace App\Models;

use App\Models\Concerns\ConFechasPrecisas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushToken extends Model
{
    use ConFechasPrecisas;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = 'actualizado_en';

    protected $table = 'push_tokens';

    protected $fillable = ['usuario_id', 'token', 'plataforma'];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }
}
