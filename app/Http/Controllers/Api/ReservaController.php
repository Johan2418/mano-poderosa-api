<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AvanzarReservaRequest;
use App\Http\Requests\EntregarRequest;
use App\Http\Requests\ListarReservasRequest;
use App\Http\Requests\ReservaRequest;
use App\Http\Resources\ReservaResource;
use App\Models\Reserva;
use App\Services\ReservasServicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReservaController extends Controller
{
    public function __construct(private readonly ReservasServicio $servicio) {}

    public function index(ListarReservasRequest $peticion): JsonResponse
    {
        $reservas = $this->servicio->listar($peticion->user(), $peticion->estado(), $peticion->clienteId());

        return response()->json(['reservas' => ReservaResource::collection($reservas)]);
    }

    public function show(Request $peticion, int $id): JsonResponse
    {
        return $this->reserva($this->servicio->obtener($id, $peticion->user()));
    }

    public function store(ReservaRequest $peticion): JsonResponse
    {
        $opcionales = $peticion->opcionales();
        $reserva = $this->servicio->crear(
            $peticion->user(), $peticion->items(), $opcionales['nota'] ?? null, $opcionales['horaRetiro'] ?? null,
            $peticion->claveIdempotencia(),
        );

        // Con una clave ya usada llega la reserva original, que no se acaba de crear.
        return $this->reserva($reserva, $reserva->wasRecentlyCreated ? 201 : 200);
    }

    public function update(ReservaRequest $peticion, int $id): JsonResponse
    {
        return $this->reserva($this->servicio->editar($id, $peticion->user(), $peticion->items(), $peticion->opcionales()));
    }

    public function avanzar(AvanzarReservaRequest $peticion, int $id): JsonResponse
    {
        return $this->reserva($this->servicio->avanzar($id, $peticion->user(), $peticion->estado()));
    }

    public function cancelar(Request $peticion, int $id): JsonResponse
    {
        return $this->reserva($this->servicio->cancelar($id, $peticion->user()));
    }

    public function entregar(EntregarRequest $peticion, int $id): JsonResponse
    {
        return $this->reserva($this->servicio->entregar($id, $peticion->user(), $peticion->datos()));
    }

    private function reserva(Reserva $reserva, int $estado = 200): JsonResponse
    {
        return response()->json(['reserva' => new ReservaResource($reserva)], $estado);
    }
}
