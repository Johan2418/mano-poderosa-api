<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ErrorApp;
use App\Http\Controllers\Controller;
use App\Http\Requests\QuitarPushTokenRequest;
use App\Http\Requests\RegistrarPushTokenRequest;
use App\Models\PushToken;
use App\Services\ProductosServicio;
use App\Services\ReservasServicio;
use App\Support\Fecha;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

use function Illuminate\Support\defer;

/** Token Expo del dispositivo del usuario en sesión. */
class PushTokenController extends Controller
{
    public function store(RegistrarPushTokenRequest $peticion, ProductosServicio $productos, ReservasServicio $reservas): JsonResponse
    {
        // Un solo UPSERT atómico: si el token ya existía (otro usuario en el mismo celular) se reasigna.
        $fila = DB::selectOne(
            'INSERT INTO push_tokens (usuario_id, token, plataforma) VALUES (?, ?, ?)
             ON CONFLICT (token) DO UPDATE
               SET usuario_id = EXCLUDED.usuario_id, plataforma = EXCLUDED.plataforma, actualizado_en = now()
             RETURNING id, token, plataforma, actualizado_en',
            [$peticion->user()->id, $peticion->validated('token'), $peticion->validated('plataforma')],
        );
        $pushToken = (new PushToken)->newFromBuilder((array) $fila);
        // Los avisos de vencimiento que esperaban un dispositivo salen ahora, no en la próxima consulta.
        defer($peticion->user()->rol === 'admin'
            ? fn () => $productos->avisarPorVencerSinFallar()
            : fn () => $reservas->avisarPorVencerSinFallar());

        return response()->json(['pushToken' => [
            'id' => $pushToken->id,
            'token' => $pushToken->token,
            'plataforma' => $pushToken->plataforma,
            'actualizadoEn' => Fecha::iso($pushToken->actualizado_en),
        ]], 201);
    }

    public function destroy(QuitarPushTokenRequest $peticion): Response
    {
        $borrados = PushToken::where('usuario_id', $peticion->user()->id)
            ->where('token', $peticion->validated('token'))
            ->delete();
        if ($borrados === 0) {
            throw ErrorApp::noEncontrado('El token no está registrado para tu usuario.');
        }

        return response()->noContent();
    }
}
