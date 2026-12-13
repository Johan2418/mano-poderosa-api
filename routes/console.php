<?php

use App\Console\Commands\VencerReservas;
use Illuminate\Support\Facades\Schedule;

// El bloqueo contra solapamientos vive en cache_locks (tabla ya migrada) y caduca a los 10 minutos,
// por si el proceso muere sin liberarlo. Vencer dos veces a la vez tampoco repetiría devoluciones.
Schedule::command(VencerReservas::class)
    ->cron(VencerReservas::expresionCron(config('manodura.intervalo_vencimiento_minutos')))
    ->withoutOverlapping(10);
