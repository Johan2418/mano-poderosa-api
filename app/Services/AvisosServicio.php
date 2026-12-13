<?php

namespace App\Services;

use App\Models\PushToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisos push a través de la API de Expo.
 *
 * Son "fail-soft": cualquier error (red, respuesta inválida, base de datos) se registra y nunca se propaga.
 * Se llaman DESPUÉS de confirmar la transacción: el envío es una llamada HTTP síncrona y no debe
 * mantener abierta ninguna transacción. Tiempo acotado: 3 s de conexión, 5 s por lote, y tras un
 * fallo de conexión no se intentan más lotes.
 */
class AvisosServicio
{
    private const URL = 'https://exp.host/--/api/v2/push/send';

    private const LOTE = 100;

    private const PATRON_TOKEN = '/^(?:Exponent|Expo)PushToken\[.+\]\z/s';

    public function avisarAdmins(string $titulo, string $cuerpo, array $datos): void
    {
        $this->avisar(
            fn () => PushToken::whereHas('usuario', fn ($q) => $q->where('rol', 'admin'))->pluck('token')->all(),
            $titulo, $cuerpo, $datos,
        );
    }

    public function avisarCliente(int $clienteId, string $titulo, string $cuerpo, array $datos): void
    {
        $this->avisar(
            fn () => PushToken::whereIn('usuario_id', fn ($q) => $q->select('usuario_id')->from('clientes')->where('id', $clienteId))->pluck('token')->all(),
            $titulo, $cuerpo, $datos,
        );
    }

    private function avisar(callable $obtenerTokens, string $titulo, string $cuerpo, array $datos): void
    {
        try {
            $tokens = array_values(array_filter($obtenerTokens(), fn ($t) => preg_match(self::PATRON_TOKEN, $t) === 1));
            if ($tokens === []) {
                return;
            }

            $mensajes = array_map(fn ($to) => [
                'to' => $to,
                'sound' => 'default',
                // Canal de Android que crea la app (src/services/notificaciones.js).
                'channelId' => 'default',
                'title' => $titulo,
                'body' => $cuerpo,
                // Objeto, no lista: un arreglo vacío se serializaría como [].
                'data' => (object) $datos,
            ], $tokens);

            $invalidos = [];
            foreach (array_chunk($mensajes, self::LOTE) as $lote) {
                try {
                    $invalidos = [...$invalidos, ...$this->enviarLote($lote)];
                } catch (ConnectionException $e) {
                    $this->registrar('No se pudo conectar con Expo', $e);
                    break;
                } catch (Throwable $e) {
                    $this->registrar('Falló un lote de avisos', $e);
                }
            }

            if ($invalidos !== []) {
                PushToken::whereIn('token', $invalidos)->delete();
            }
        } catch (Throwable $e) {
            $this->registrar('No se pudo enviar el aviso', $e);
        }
    }

    /** Envía un lote y devuelve los tokens que Expo informa como DeviceNotRegistered. */
    private function enviarLote(array $lote): array
    {
        $peticion = Http::connectTimeout(3)->timeout(5)->acceptJson()->asJson();
        if ($token = config('manodura.expo_access_token')) {
            $peticion = $peticion->withToken($token);
        }

        /** @var Response $respuesta */
        $respuesta = $peticion->post(self::URL, $lote);
        if (! $respuesta->successful()) {
            $this->registrar('Expo respondió '.$respuesta->status());

            return [];
        }

        $cuerpo = $respuesta->json();
        if (is_array($cuerpo) && ! empty($cuerpo['errors'])) {
            $this->registrar('Expo rechazó el lote: '.json_encode($cuerpo['errors']));
        }
        $tickets = is_array($cuerpo) ? ($cuerpo['data'] ?? null) : null;
        // Los tickets llegan en el mismo orden que los mensajes; sin esa correspondencia no se puede asignar nada.
        if (! is_array($tickets) || count($tickets) !== count($lote)) {
            $this->registrar('Expo devolvió una respuesta inesperada');

            return [];
        }

        $invalidos = [];
        foreach (array_values($tickets) as $i => $ticket) {
            if (! is_array($ticket)) {
                $this->registrar('Expo devolvió un ticket inesperado');

                continue;
            }
            if (($ticket['status'] ?? null) !== 'error') {
                continue;
            }
            $to = $lote[$i]['to'];
            $this->registrar('Error para '.$to.': '.($ticket['message'] ?? 'sin detalle'));
            if (($ticket['details']['error'] ?? null) === 'DeviceNotRegistered') {
                $invalidos[] = $to;
            }
        }

        return $invalidos;
    }

    private function registrar(string $mensaje, ?Throwable $error = null): void
    {
        if ($error) {
            $mensaje .= ': '.$error->getMessage();
        }
        // Los tokens completos no se guardan en el log (ni los que Expo repite en sus mensajes).
        $mensaje = preg_replace_callback(
            '/(?:Exponent|Expo)PushToken\[[^\]]*\]?/',
            fn ($m) => mb_substr($m[0], 0, 22).'…',
            $mensaje,
        );
        Log::warning('[push] '.$mensaje);
    }
}
