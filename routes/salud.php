<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// Sin prefijo ni middleware de sesión: lo usan los monitores de la plataforma.
Route::get('/salud', function () {
    try {
        DB::select('select 1');
    } catch (Throwable) {
        return response()->json(['estado' => 'error', 'baseDatos' => 'sin conexión'], 503);
    }

    return response()->json(['estado' => 'ok', 'baseDatos' => 'ok', 'hora' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')]);
});
