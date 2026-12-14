<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\EstadisticasRequest;
use App\Services\EstadisticasServicio;
use Illuminate\Http\JsonResponse;

class EstadisticaController extends Controller
{
    public function __construct(private readonly EstadisticasServicio $servicio) {}

    public function index(EstadisticasRequest $peticion): JsonResponse
    {
        return response()->json($this->servicio->resumen($peticion->dias()));
    }
}
