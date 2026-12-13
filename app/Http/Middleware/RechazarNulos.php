<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorApp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ningún campo del contrato admite el carácter nulo (\0): se rechaza en claves y valores
 * del cuerpo (JSON o multipart) y de la query. No inspecciona el contenido de los archivos.
 */
class RechazarNulos
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/*')) {
            return $next($request);
        }

        $detalles = [];
        // input() reúne el cuerpo (JSON o formulario) y la query; los archivos quedan fuera.
        $this->buscar($request->input(), '', $detalles);

        if ($detalles) {
            throw ErrorApp::validacion('Los datos enviados no son válidos.', $detalles);
        }

        return $next($request);
    }

    private function buscar(mixed $valor, string $ruta, array &$detalles): void
    {
        if (is_string($valor)) {
            if (str_contains($valor, "\0")) {
                $detalles[] = ['campo' => $ruta, 'mensaje' => 'Contiene caracteres no permitidos.'];
            }

            return;
        }
        if (! is_array($valor)) {
            return;
        }
        foreach ($valor as $clave => $hijo) {
            $clave = (string) $clave;
            $subruta = $ruta === '' ? $clave : "$ruta.$clave";
            if (str_contains($clave, "\0")) {
                $detalles[] = ['campo' => $subruta, 'mensaje' => 'Contiene caracteres no permitidos.'];
            }
            $this->buscar($hijo, $subruta, $detalles);
        }
    }
}
