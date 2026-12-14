<?php

namespace App\Providers;

use App\Exceptions\ErrorApp;
use App\Models\Usuario;
use App\Services\AuthServicio;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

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

        RateLimiter::for('auth', function (Request $peticion) {
            // Cambio de clave: el mismo cupo por correo e IP que el inicio de sesión, con el correo del
            // usuario autenticado (auth:sanctum ya corrió), nunca con uno que venga en el cuerpo.
            if ($peticion->route()?->named('auth.clave')) {
                $usuario = $peticion->user();

                return $this->limitesAuth(
                    $peticion,
                    $usuario instanceof Usuario ? $usuario->correo : null,
                    // Solo la clave actual incorrecta: es el único 400 que comprueba una clave.
                    fn (Response $respuesta) => ($error = $respuesta->exception ?? null) instanceof ErrorApp
                        && $error->detalles === AuthServicio::claveActualIncorrecta()->detalles,
                );
            }

            return $this->limitesAuth(
                $peticion,
                $peticion->input('correo'),
                // Clave incorrecta (401) o registro en conflicto (409). Un acierto o un formulario inválido no cuentan.
                fn (Response $respuesta) => in_array($respuesta->getStatusCode(), [401, 409], true),
            );
        });
    }

    /**
     * Dos límites para login, registro y cambio de clave, cada 15 minutos: uno amplio por IP, que cuenta todo, y uno
     * estricto por correo e IP, que solo cuenta los rechazos. Así una red compartida (un aula) no se
     * bloquea por los aciertos ni por los errores de otra cuenta.
     *
     * El middleware guarda la clave con hash: ni el correo ni la IP quedan en claro en la caché.
     *
     * @return list<Limit>
     */
    private function limitesAuth(Request $peticion, mixed $correo, Closure $esRechazo): array
    {
        $ip = $peticion->ip();
        $limites = [Limit::perMinutes(15, config('manodura.limite_intentos_ip'))->by("ip:{$ip}")];

        // Sin un correo de texto la validación responde 400 y no se prueba ninguna clave: basta el límite por IP.
        if (is_string($correo) && $correo !== '') {
            $limites[] = Limit::perMinutes(15, config('manodura.limite_intentos_correo'))
                // Normalizado como en AuthServicio (TrimStrings ya quitó los espacios).
                ->by("correo:{$ip}|".mb_strtolower($correo))
                ->after($esRechazo);
        }

        return $limites;
    }
}
