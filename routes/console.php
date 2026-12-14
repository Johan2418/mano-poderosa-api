<?php

use App\Console\Commands\AvisarProductosPorVencer;
use App\Console\Commands\VencerReservas;
use Illuminate\Support\Facades\Schedule;

// El bloqueo contra solapamientos vive en cache_locks (tabla ya migrada) y caduca a los 10 minutos,
// por si el proceso muere sin liberarlo. Vencer dos veces a la vez tampoco repetiría devoluciones.
Schedule::command(VencerReservas::class)
    ->cron(VencerReservas::expresionCron(config('manodura.intervalo_vencimiento_minutos')))
    ->withoutOverlapping(10);

// Aviso diario de productos por vencer. Se intenta cada hora en horario de la tienda (Render gratis
// puede estar dormido a la hora exacta); la marca del día en avisos_diarios evita repetirlo.
Schedule::command(AvisarProductosPorVencer::class)
    ->hourly()
    ->between('08:00', '20:00')
    ->timezone(config('manodura.tienda_zona_horaria'))
    ->withoutOverlapping(10);

// Borra los tokens que vencieron hace más de un día (duran 7, ver config/sanctum.php).
Schedule::command('sanctum:prune-expired --hours=24')->daily();
