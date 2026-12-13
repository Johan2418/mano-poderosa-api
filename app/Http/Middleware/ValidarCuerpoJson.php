<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorApp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Rechaza cuerpos JSON de más de 100 KB o mal formados, antes de llegar a las rutas. */
class ValidarCuerpoJson
{
    private const LIMITE_BYTES = 100 * 1024;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/*') || ! $request->isJson()) {
            return $next($request);
        }

        $cuerpo = $request->getContent();

        if (strlen($cuerpo) > self::LIMITE_BYTES) {
            throw new ErrorApp(413, 'CUERPO_DEMASIADO_GRANDE', 'El cuerpo es demasiado grande.');
        }

        if (trim($cuerpo) !== '') {
            json_decode($cuerpo);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ErrorApp::validacion('El cuerpo no es JSON válido.', codigo: 'JSON_INVALIDO');
            }
        }

        return $next($request);
    }
}
