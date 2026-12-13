<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AjusteRequest;
use App\Http\Requests\CargoRequest;
use App\Http\Requests\CrearClienteRequest;
use App\Http\Requests\LimiteCreditoRequest;
use App\Http\Requests\ListarClientesRequest;
use App\Http\Resources\ClienteResource;
use App\Http\Resources\MovimientoResource;
use App\Services\ClientesServicio;
use App\Services\CuentasServicio;
use Illuminate\Http\JsonResponse;

class ClienteController extends Controller
{
    public function __construct(
        private readonly ClientesServicio $servicio,
        private readonly CuentasServicio $cuentas,
    ) {}

    public function index(ListarClientesRequest $peticion): JsonResponse
    {
        return response()->json(['clientes' => ClienteResource::collection($this->servicio->listar($peticion->busqueda()))]);
    }

    public function store(CrearClienteRequest $peticion): JsonResponse
    {
        $cliente = $this->servicio->registrarMostrador($peticion->validated('nombre'), $peticion->validated('telefono'), $peticion->limite());

        return $this->cliente($cliente, 201);
    }

    public function show(int $id): JsonResponse
    {
        return $this->cliente($this->servicio->detalle($id));
    }

    public function limiteCredito(LimiteCreditoRequest $peticion, int $id): JsonResponse
    {
        return $this->cliente($this->servicio->actualizarLimite($id, $peticion->limite()));
    }

    public function cargo(CargoRequest $peticion, int $id): JsonResponse
    {
        $movimiento = $this->cuentas->anotarCargo($id, $peticion->monto(), $peticion->descripcion(), $peticion->user());

        return response()->json(['movimiento' => new MovimientoResource($movimiento)], 201);
    }

    public function ajuste(AjusteRequest $peticion, int $id): JsonResponse
    {
        $movimiento = $this->cuentas->registrarAjuste($id, $peticion->monto(), $peticion->descripcion(), $peticion->user());

        return response()->json(['movimiento' => new MovimientoResource($movimiento)], 201);
    }

    private function cliente($cliente, int $estado = 200): JsonResponse
    {
        return response()->json(['cliente' => new ClienteResource($cliente)], $estado);
    }
}
