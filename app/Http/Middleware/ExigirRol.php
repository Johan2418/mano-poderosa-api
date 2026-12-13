<?php

namespace App\Http\Middleware;

use App\Exceptions\ErrorApp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Uso: rol:admin o rol:cliente. Va después de auth:sanctum. */
class ExigirRol
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $usuario = $request->user();
        if (! $usuario) {
            throw ErrorApp::noAutenticado('Debes iniciar sesión.');
        }
        if (! in_array($usuario->rol, $roles, true)) {
            throw ErrorApp::prohibido('No tienes permiso para esta acción.');
        }

        return $next($request);
    }
}
