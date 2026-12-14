<?php

use App\Http\Controllers\Api\ArchivoController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClienteController;
use App\Http\Controllers\Api\CuentaController;
use App\Http\Controllers\Api\EstadisticaController;
use App\Http\Controllers\Api\PagoController;
use App\Http\Controllers\Api\ProductoController;
use App\Http\Controllers\Api\PushTokenController;
use App\Http\Controllers\Api\ReservaController;
use Illuminate\Support\Facades\Route;

// Las rutas de la API se registran aquí (prefijo /api/v1).

Route::prefix('auth')->group(function () {
    Route::post('registro', [AuthController::class, 'registro'])->middleware('throttle:auth');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:auth');
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
    Route::get('yo', [AuthController::class, 'yo'])->middleware('auth:sanctum');
    // auth:sanctum corre antes que el limitador: el correo del límite es el del usuario autenticado.
    Route::post('clave', [AuthController::class, 'cambiarClave'])->middleware(['auth:sanctum', 'throttle:auth'])->name('auth.clave');
});

Route::post('archivos', [ArchivoController::class, 'store'])->middleware('auth:sanctum');
// Fuera de auth:sanctum: los archivos públicos se descargan sin token.
Route::get('archivos/{id}', [ArchivoController::class, 'show']);

Route::get('cuenta', [CuentaController::class, 'show'])->middleware(['auth:sanctum', 'rol:cliente']);

Route::prefix('clientes')->middleware(['auth:sanctum', 'rol:admin'])->controller(ClienteController::class)->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::get('{id}', 'show');
    Route::patch('{id}/limite-credito', 'limiteCredito');
    Route::post('{id}/cargos', 'cargo');
    Route::post('{id}/ajustes', 'ajuste');
});

Route::get('estadisticas', [EstadisticaController::class, 'index'])->middleware(['auth:sanctum', 'rol:admin']);

Route::prefix('productos')->middleware('auth:sanctum')->controller(ProductoController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('{id}', 'show');

    Route::middleware('rol:admin')->group(function () {
        Route::post('/', 'store');
        Route::patch('{id}', 'update');
        Route::delete('{id}', 'destroy');
        Route::post('{id}/reposicion', 'reposicion');
        Route::post('{id}/salida', 'salida');
        Route::post('{id}/conteo', 'conteo');
        Route::post('{id}/imagen', 'imagen');
        Route::get('{id}/movimientos-stock', 'movimientosStock');
    });
});

Route::prefix('reservas')->middleware('auth:sanctum')->controller(ReservaController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('{id}', 'show');
    Route::post('/', 'store')->middleware('rol:cliente');
    Route::put('{id}', 'update')->middleware('rol:cliente');
    Route::post('{id}/avanzar', 'avanzar')->middleware('rol:admin');
    Route::post('{id}/cancelar', 'cancelar');
    Route::post('{id}/entregar', 'entregar')->middleware('rol:admin');
});

Route::prefix('pagos')->middleware('auth:sanctum')->controller(PagoController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('{id}', 'show');
    Route::post('/', 'store')->middleware('rol:cliente');
    Route::post('{id}/aprobar', 'aprobar')->middleware('rol:admin');
    Route::post('{id}/rechazar', 'rechazar')->middleware('rol:admin');
});

Route::prefix('push-tokens')->middleware('auth:sanctum')->controller(PushTokenController::class)->group(function () {
    Route::post('/', 'store');
    Route::delete('/', 'destroy');
});
