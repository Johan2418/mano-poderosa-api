<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecibeArchivo;
use App\Http\Controllers\Controller;
use App\Http\Resources\ArchivoResource;
use App\Services\ArchivosServicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ArchivoController extends Controller
{
    use RecibeArchivo;

    public function __construct(private readonly ArchivosServicio $servicio) {}

    public function store(Request $peticion): JsonResponse
    {
        $archivo = $this->archivoRecibido($peticion);

        return response()->json([
            'archivo' => new ArchivoResource($this->servicio->guardar($archivo, $peticion->user(), publico: false)),
        ], 201);
    }

    /** Fuera de auth:sanctum: un token ausente o inválido cuenta como anónimo. */
    public function show(int $id): Response
    {
        $r = $this->servicio->descargar($id, auth('sanctum')->user());
        $archivo = $r['archivo'];

        return response($r['datos'], 200, [
            'Content-Type' => $archivo->mime,
            'Content-Length' => (string) strlen($r['datos']),
            'Content-Disposition' => "inline; filename=\"archivo-{$archivo->id}\"",
            'Cache-Control' => $archivo->publico ? 'public, max-age=86400' : 'private, no-store',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
