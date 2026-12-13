<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        // Login y registro comparten el límite por IP (se lee la configuración en cada petición).
        RateLimiter::for('auth', fn (Request $peticion) => Limit::perMinutes(15, config('manodura.limite_intentos_auth'))
            ->by($peticion->ip()));
    }
}
