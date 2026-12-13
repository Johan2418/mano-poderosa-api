<?php

use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

// Las rutas de la API se registran aquí (prefijo /api/v1).

Route::prefix('auth')->group(function () {
    Route::post('registro', [AuthController::class, 'registro'])->middleware('throttle:auth');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:auth');
    Route::get('yo', [AuthController::class, 'yo'])->middleware('auth:sanctum');
});
