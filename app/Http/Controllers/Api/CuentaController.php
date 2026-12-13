<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ErrorApp;
use App\Http\Controllers\Controller;
use App\Http\Resources\ClienteResource;
use App\Http\Resources\MovimientoResource;
use App\Services\CuentasServicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Deuda e historial del cliente en sesión. */
class CuentaController extends Controller
{
    public function __construct(private readonly CuentasServicio $servicio) {}

    public function show(Request $peticion): JsonResponse
    {
        $clienteId = $peticion->user()->cliente?->id
            ?? throw ErrorApp::noEncontrado('Tu usuario no tiene un cliente asociado.');
        $cliente = $this->servicio->cliente($clienteId);

        return response()->json([
            'cliente' => new ClienteResource($cliente),
            'deuda' => $cliente->deuda(),
            'limiteCredito' => $cliente->limiteEfectivo(),
            'movimientos' => MovimientoResource::collection($this->servicio->movimientos($clienteId)),
        ]);
    }
}
