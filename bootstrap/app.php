<?php

use App\Exceptions\ErrorApp;
use App\Http\Middleware\ExigirRol;
use App\Http\Middleware\RechazarNulos;
use App\Http\Middleware\ValidarCuerpoJson;
use App\Support\ErrorBaseDatos;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        then: function () {
            // /salud va fuera del prefijo y sin middleware de sesión.
            Route::middleware('api')->group(base_path('routes/salud.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global (no del grupo api) para que también valide las rutas inexistentes.
        // Después de HandleCors, para que sus respuestas lleven la cabecera CORS. Orden: primero
        // valida el JSON y luego rechaza los nulos, antes de ValidatePostSize (que respondería
        // ARCHIVO_DEMASIADO_GRANDE a un JSON enorme) y de TrimStrings (trim() también quita los
        // \0 de los extremos y los ocultaría).
        $middleware->insertAfter(HandleCors::class, [ValidarCuerpoJson::class, RechazarNulos::class]);

        // Un proxy delante (Render, etc.), como `trust proxy: 1` de Express: solo se confía
        // en el par directo (REMOTE_ADDR), así la IP es la última entrada de X-Forwarded-For
        // y el cliente no puede falsearla con su propia cabecera.
        $middleware->trustProxies(at: ['REMOTE_ADDR']);
        // La clave conserva sus espacios; la hora y el código de retiro se validan tal como llegan.
        $middleware->trimStrings(except: ['clave', 'claveActual', 'claveNueva', 'horaRetiro', 'codigo']);
        // Es una API: nunca se redirige a una pantalla de login.
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->alias(['rol' => ExigirRol::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);
        // Los errores de negocio son respuestas esperadas, no fallos.
        $exceptions->dontReport(ErrorApp::class);
        // No devuelve nada: el registro normal continúa, ya sin los valores de las filas.
        $exceptions->report(function (Throwable $e): void {
            ErrorBaseDatos::ocultarValores($e);
        });

        $respuesta = fn (int $estado, string $codigo, string $mensaje, mixed $detalles = null) => response()->json([
            'error' => array_filter(
                ['codigo' => $codigo, 'mensaje' => $mensaje, 'detalles' => $detalles],
                fn ($valor) => $valor !== null,
            ),
        ], $estado);

        $exceptions->render(function (Throwable $e, Request $peticion) use ($respuesta) {
            if ($e instanceof ErrorApp) {
                return $respuesta($e->estado, $e->codigo, $e->getMessage(), $e->detalles);
            }
            if ($e instanceof ValidationException) {
                $detalles = [];
                foreach ($e->errors() as $campo => $mensajes) {
                    foreach ($mensajes as $mensaje) {
                        $detalles[] = ['campo' => $campo, 'mensaje' => $mensaje];
                    }
                }

                return $respuesta(400, 'VALIDACION', 'Los datos enviados no son válidos.', $detalles);
            }
            if ($e instanceof AuthenticationException) {
                return $respuesta(
                    401,
                    'NO_AUTENTICADO',
                    $peticion->bearerToken() ? 'El token no es válido o expiró.' : 'Debes iniciar sesión.',
                );
            }
            if ($e instanceof NotFoundHttpException && $e->getPrevious() instanceof ModelNotFoundException) {
                return $respuesta(404, 'NO_ENCONTRADO', 'El recurso no existe.');
            }
            if ($e instanceof ModelNotFoundException) {
                return $respuesta(404, 'NO_ENCONTRADO', 'El recurso no existe.');
            }
            if ($e instanceof NotFoundHttpException || $e instanceof MethodNotAllowedHttpException) {
                return $respuesta(404, 'RUTA_NO_ENCONTRADA', "No existe {$peticion->method()} /{$peticion->path()}.");
            }
            if ($e instanceof ThrottleRequestsException) {
                // Conserva Retry-After y X-RateLimit-*: la app puede mostrar cuánto falta.
                return $respuesta(429, 'DEMASIADOS_INTENTOS', 'Demasiados intentos. Espera unos minutos.')->withHeaders($e->getHeaders());
            }
            if ($e instanceof PostTooLargeException) {
                return $respuesta(413, 'ARCHIVO_DEMASIADO_GRANDE', 'El archivo supera el máximo de 5 MB.');
            }
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403) {
                return $respuesta(403, 'PROHIBIDO', 'No tienes permiso para esta acción.');
            }
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
                return $respuesta($e->getStatusCode(), 'ERROR_HTTP', 'No se pudo procesar la petición.');
            }
            if ($e instanceof QueryException) {
                $sqlstate = $e->errorInfo[0] ?? (string) $e->getCode();
                $conocido = match ($sqlstate) {
                    '23505' => ['CONFLICTO', 'El registro ya existe.'],
                    '23514' => ['RESTRICCION_VIOLADA', 'La operación viola una regla de datos.'],
                    '23503' => ['REFERENCIA_INVALIDA', 'Un registro relacionado no existe.'],
                    default => null,
                };
                if ($conocido) {
                    return $respuesta(409, $conocido[0], $conocido[1]);
                }
            }

            return $respuesta(
                500,
                'ERROR_INTERNO',
                'Ocurrió un error inesperado.',
                config('app.debug') ? ['mensaje' => $e->getMessage()] : null,
            );
        });
    })->create();
