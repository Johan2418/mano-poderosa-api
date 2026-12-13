<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListarPagosRequest;
use App\Http\Requests\RechazarPagoRequest;
use App\Http\Requests\SubirPagoRequest;
use App\Http\Resources\PagoResource;
use App\Models\Pago;
use App\Services\PagosServicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PagoController extends Controller
{
    public function __construct(private readonly PagosServicio $servicio) {}

    public function index(ListarPagosRequest $peticion): JsonResponse
    {
        $pagos = $this->servicio->listar($peticion->user(), $peticion->estado(), $peticion->clienteId());

        return response()->json(['pagos' => PagoResource::collection($pagos)]);
    }

    public function show(Request $peticion, int $id): JsonResponse
    {
        return $this->pago($this->servicio->obtener($id, $peticion->user()));
    }

    public function store(SubirPagoRequest $peticion): JsonResponse
    {
        return $this->pago($this->servicio->subir($peticion->user(), $peticion->archivo(), $peticion->monto(), $peticion->nota()), 201);
    }

    public function aprobar(Request $peticion, int $id): JsonResponse
    {
        return $this->pago($this->servicio->aprobar($id, $peticion->user()));
    }

    public function rechazar(RechazarPagoRequest $peticion, int $id): JsonResponse
    {
        return $this->pago($this->servicio->rechazar($id, $peticion->user(), $peticion->motivo()));
    }

    private function pago(Pago $pago, int $estado = 200): JsonResponse
    {
        return response()->json(['pago' => new PagoResource($pago)], $estado);
    }
}
