<?php

namespace App\Console\Commands;

use App\Services\ProductosServicio;
use Illuminate\Console\Command;

class AvisarProductosPorVencer extends Command
{
    protected $signature = 'productos:avisar-vencimiento';

    protected $description = 'Avisa a los administradores de los productos por vencer (una vez por día)';

    public function handle(ProductosServicio $servicio): int
    {
        if ($servicio->avisarPorVencer()) {
            $this->info('Aviso de productos por vencer enviado.');
        }

        return self::SUCCESS;
    }
}
