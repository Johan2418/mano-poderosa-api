<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CambiarClaveRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\LogoutRequest;
use App\Http\Requests\RegistroRequest;
use App\Http\Resources\UsuarioResource;
use App\Services\AuthServicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AuthController extends Controller
{
    public function __construct(private readonly AuthServicio $servicio) {}

    public function registro(RegistroRequest $peticion): JsonResponse
    {
        $r = $this->servicio->registrar($peticion->validated());

        return response()->json([
            'token' => $r['token'],
            'usuario' => new UsuarioResource($r['usuario']),
            'clienteVinculado' => $r['clienteVinculado'],
        ], 201);
    }

    public function login(LoginRequest $peticion): JsonResponse
    {
        $r = $this->servicio->iniciarSesion($peticion->validated('correo'), $peticion->validated('clave'));

        return response()->json(['token' => $r['token'], 'usuario' => new UsuarioResource($r['usuario'])]);
    }

    public function logout(LogoutRequest $peticion): Response
    {
        $this->servicio->cerrarSesion($peticion->user(), $peticion->validated('pushToken'));

        return response()->noContent();
    }

    public function cambiarClave(CambiarClaveRequest $peticion): Response
    {
        $this->servicio->cambiarClave(
            $peticion->user(), $peticion->validated('claveActual'), $peticion->validated('claveNueva'), $peticion->validated('pushToken'),
        );

        return response()->noContent();
    }

    public function yo(Request $peticion): JsonResponse
    {
        return response()->json(['usuario' => new UsuarioResource($peticion->user())]);
    }
}
