<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Ids que caben en el integer de PostgreSQL; otro valor en la URL es 404 RUTA_NO_ENCONTRADA.
        Route::pattern('id', '[0-9]{1,9}');

        // Un id de token que no cabe en bigint desbordaría la consulta (500): se trata como sin token.
        Sanctum::getAccessTokenFromRequestUsing(function (Request $peticion) {
            $token = $peticion->bearerToken();
            if ($token !== null && str_contains($token, '|') && ! preg_match('/^\d{1,18}\|/', $token)) {
                return null;
            }

            return $token;
        });

        // Login y registro comparten el límite por IP (se lee la configuración en cada petición).
        RateLimiter::for('auth', fn (Request $peticion) => Limit::perMinutes(15, config('manodura.limite_intentos_auth'))
            ->by($peticion->ip()));
    }
}
