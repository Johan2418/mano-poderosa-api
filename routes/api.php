<?php

use App\Http\Controllers\Api\ArchivoController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProductoController;
use Illuminate\Support\Facades\Route;

// Las rutas de la API se registran aquí (prefijo /api/v1).

Route::prefix('auth')->group(function () {
    Route::post('registro', [AuthController::class, 'registro'])->middleware('throttle:auth');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:auth');
    Route::get('yo', [AuthController::class, 'yo'])->middleware('auth:sanctum');
});

Route::post('archivos', [ArchivoController::class, 'store'])->middleware('auth:sanctum');
// Fuera de auth:sanctum: los archivos públicos se descargan sin token.
Route::get('archivos/{id}', [ArchivoController::class, 'show']);

Route::prefix('productos')->middleware('auth:sanctum')->controller(ProductoController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('{id}', 'show');

    Route::middleware('rol:admin')->group(function () {
        Route::post('/', 'store');
        Route::patch('{id}', 'update');
        Route::delete('{id}', 'destroy');
        Route::post('{id}/reposicion', 'reposicion');
        Route::post('{id}/conteo', 'conteo');
        Route::post('{id}/imagen', 'imagen');
        Route::get('{id}/movimientos-stock', 'movimientosStock');
    });
});
