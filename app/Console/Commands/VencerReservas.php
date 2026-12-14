<?php

namespace App\Console\Commands;

use App\Services\ReservasServicio;
use Illuminate\Console\Command;

class VencerReservas extends Command
{
    protected $signature = 'reservas:vencer';

    protected $description = 'Vence las reservas cuyo plazo pasó, devuelve su stock y avisa las que están por vencer';

    public function handle(ReservasServicio $servicio): int
    {
        $cantidad = $servicio->vencerExpiradas();
        if ($cantidad > 0) {
            $this->info("{$cantidad} reserva(s) vencida(s).");
        }
        $avisadas = $servicio->avisarPorVencer();
        if ($avisadas > 0) {
            $this->info("{$avisadas} aviso(s) de reserva por vencer.");
        }

        return self::SUCCESS;
    }

    /** Cada N minutos. El campo de minutos de cron solo admite pasos de 1 a 59: lo demás se ajusta. */
    public static function expresionCron(int $minutos): string
    {
        return '*/'.max(1, min(59, $minutos)).' * * * *';
    }
}
