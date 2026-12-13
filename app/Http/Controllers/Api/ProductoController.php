<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RecibeArchivo;
use App\Http\Controllers\Controller;
use App\Http\Requests\ActualizarProductoRequest;
use App\Http\Requests\CantidadProductoRequest;
use App\Http\Requests\ContarProductoRequest;
use App\Http\Requests\CrearProductoRequest;
use App\Http\Requests\ListarProductosRequest;
use App\Http\Resources\MovimientoStockResource;
use App\Http\Resources\ProductoResource;
use App\Services\ProductosServicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductoController extends Controller
{
    use RecibeArchivo;

    public function __construct(private readonly ProductosServicio $servicio) {}

    public function index(ListarProductosRequest $peticion): JsonResponse
    {
        $productos = $this->servicio->listar($peticion->user(), $peticion->incluirInactivos());

        return response()->json(['productos' => ProductoResource::collection($productos)]);
    }

    public function show(Request $peticion, int $id): JsonResponse
    {
        return $this->producto($this->servicio->obtener($id, $peticion->user()));
    }

    public function store(CrearProductoRequest $peticion): JsonResponse
    {
        return $this->producto($this->servicio->crear($peticion->datos(), $peticion->user()), 201);
    }

    public function update(ActualizarProductoRequest $peticion, int $id): JsonResponse
    {
        return $this->producto($this->servicio->actualizar($id, $peticion->datos()));
    }

    public function destroy(int $id): JsonResponse
    {
        return $this->producto($this->servicio->eliminar($id));
    }

    public function reposicion(CantidadProductoRequest $peticion, int $id): JsonResponse
    {
        $datos = $peticion->validated();

        return $this->producto($this->servicio->reponer($id, (int) $datos['cantidad'], $datos['nota'] ?? null, $peticion->user()));
    }

    public function salida(CantidadProductoRequest $peticion, int $id): JsonResponse
    {
        $datos = $peticion->validated();

        return $this->producto($this->servicio->retirar($id, (int) $datos['cantidad'], $datos['nota'] ?? null, $peticion->user()));
    }

    public function conteo(ContarProductoRequest $peticion, int $id): JsonResponse
    {
        return $this->producto($this->servicio->contar($id, (int) $peticion->validated('stock'), $peticion->user()));
    }

    public function imagen(Request $peticion, int $id): JsonResponse
    {
        return $this->producto($this->servicio->subirImagen($id, $this->archivoRecibido($peticion), $peticion->user()));
    }

    public function movimientosStock(int $id): JsonResponse
    {
        return response()->json(['movimientos' => MovimientoStockResource::collection($this->servicio->historialStock($id))]);
    }

    private function producto($producto, int $estado = 200): JsonResponse
    {
        return response()->json(['producto' => new ProductoResource($producto)], $estado);
    }
}
