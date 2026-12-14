<?php

namespace App\Services;

use App\Models\PushToken;
use GuzzleHttp\TransferStats;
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
 * mantener abierta ninguna transacción. Tiempo acotado: 3 s de conexión y 5 s por lote (2 s y 4 s en
 * el camino perezoso, que corre dentro de una petición), y tras un fallo de conexión no se intentan más lotes.
 */
class AvisosServicio
{
    private const URL = 'https://exp.host/--/api/v2/push/send';

    private const LOTE = 100;

    private const PATRON_TOKEN = '/^(?:Exponent|Expo)PushToken\[.+\]\z/s';

    /** Segundos de conexión y totales por lote. El camino perezoso (dentro de una petición) usa los cortos. */
    private const TIEMPOS = ['normal' => [3, 5], 'rapido' => [2, 4]];

    /** Devuelve false solo si es seguro que el aviso no llegó a Expo (se puede reintentar sin duplicarlo). */
    public function avisarAdmins(string $titulo, string $cuerpo, array $datos, bool $rapido = false): bool
    {
        return $this->enviar(
            fn () => [0 => [PushToken::whereHas('usuario', fn ($q) => $q->where('rol', 'admin'))->pluck('token')->all(), $titulo, $cuerpo, $datos]],
            $rapido,
            [0],
        ) === [];
    }

    public function avisarCliente(int $clienteId, string $titulo, string $cuerpo, array $datos, bool $rapido = false): bool
    {
        return $this->avisarClientes([['clienteId' => $clienteId, 'titulo' => $titulo, 'cuerpo' => $cuerpo, 'datos' => $datos]], $rapido) === [];
    }

    /**
     * Varios avisos, cada uno a los dispositivos de su cliente, en los mismos lotes de hasta 100 mensajes.
     *
     * @param  array<array-key, array{clienteId: int, titulo: string, cuerpo: string, datos: array}>  $avisos
     * @return list<array-key> Claves de los avisos que seguro no llegaron a Expo.
     */
    public function avisarClientes(array $avisos, bool $rapido = false): array
    {
        return $this->enviar(function () use ($avisos) {
            $tokens = PushToken::query()
                ->join('clientes', 'clientes.usuario_id', '=', 'push_tokens.usuario_id')
                ->whereIn('clientes.id', array_unique(array_column($avisos, 'clienteId')))
                ->get(['clientes.id as cliente_id', 'push_tokens.token'])
                ->groupBy('cliente_id');

            return array_map(fn ($aviso) => [
                $tokens->get($aviso['clienteId'])?->pluck('token')->all() ?? [], $aviso['titulo'], $aviso['cuerpo'], $aviso['datos'],
            ], $avisos);
        }, $rapido, array_keys($avisos));
    }

    /**
     * Arma un mensaje por dispositivo y los envía por lotes. Un aviso cuenta como no entregado si no
     * tiene destinatarios válidos o si ninguno de sus mensajes salió: lotes no enviados tras un fallo de conexión, conexiones que no
     * llegaron a mandar nada o lotes que Expo rechazó entero. Un corte a mitad de camino es incierto
     * (Expo pudo recibirlo) y cuenta como entregado: reintentar podría duplicar el aviso.
     *
     * @param  callable(): array<array-key, array{0: list<string>, 1: string, 2: string, 3: array}>  $obtenerAvisos
     * @param  list<array-key>  $claves  Las de $obtenerAvisos(), por si falla antes de devolverlas.
     * @return list<array-key>
     */
    private function enviar(callable $obtenerAvisos, bool $rapido, array $claves): array
    {
        $intentado = false;
        try {
            $avisos = $obtenerAvisos();
            $mensajes = [];
            $duenos = [];
            foreach ($avisos as $clave => [$tokens, $titulo, $cuerpo, $datos]) {
                foreach (array_unique(array_filter($tokens, fn ($t) => preg_match(self::PATRON_TOKEN, $t) === 1)) as $to) {
                    $mensajes[] = [
                        'to' => $to,
                        'sound' => 'default',
                        // Canal de Android que crea la app (src/services/notificaciones.js).
                        'channelId' => 'default',
                        'title' => $titulo,
                        'body' => $cuerpo,
                        // Objeto, no lista: un arreglo vacío se serializaría como [].
                        'data' => (object) $datos,
                    ];
                    $duenos[] = $clave;
                }
            }

            $porAviso = array_count_values(array_map('strval', $duenos));
            $fallidos = [];
            $invalidos = [];
            $sinConexion = false;
            foreach (array_chunk(array_keys($mensajes), self::LOTE) as $indices) {
                $lote = array_map(fn ($i) => $mensajes[$i], $indices);
                $noLlego = $sinConexion;
                if (! $sinConexion) {
                    $intentado = true;
                    $salio = false;
                    try {
                        [$noLlego, $tokensInvalidos] = $this->enviarLote($lote, $rapido, $salio);
                        $invalidos = [...$invalidos, ...$tokensInvalidos];
                    } catch (ConnectionException $e) {
                        $this->registrar('No se pudo conectar con Expo', $e);
                        $sinConexion = true;
                        $noLlego = ! $salio;
                    } catch (Throwable $e) {
                        $this->registrar('Falló un lote de avisos', $e);
                    }
                }
                if ($noLlego) {
                    foreach ($indices as $i) {
                        $fallidos[(string) $duenos[$i]] = ($fallidos[(string) $duenos[$i]] ?? 0) + 1;
                    }
                }
            }

            if ($invalidos !== []) {
                PushToken::whereIn('token', $invalidos)->delete();
            }

            // Sin ningún mensaje (no hay dispositivos válidos) el aviso tampoco llegó a nadie.
            return array_values(array_filter(array_keys($avisos), fn ($clave) => ! isset($porAviso[(string) $clave])
                || ($fallidos[(string) $clave] ?? 0) === $porAviso[(string) $clave]));
        } catch (Throwable $e) {
            $this->registrar('No se pudo enviar el aviso', $e);

            // Si falló antes del primer envío (por ejemplo, al leer los tokens), nada salió.
            return $intentado ? [] : $claves;
        }
    }

    /**
     * Envía un lote. Devuelve si Expo lo rechazó entero (no llegó) y los tokens que informa como
     * DeviceNotRegistered. `$salio` queda en true en cuanto el cuerpo empezó a enviarse.
     *
     * @return array{0: bool, 1: list<string>}
     */
    private function enviarLote(array $lote, bool $rapido, bool &$salio): array
    {
        [$conexion, $total] = self::TIEMPOS[$rapido ? 'rapido' : 'normal'];
        $peticion = Http::connectTimeout($conexion)->timeout($total)->acceptJson()->asJson()
            ->withOptions(['on_stats' => function (TransferStats $estadisticas) use (&$salio) {
                $salio = $salio || ($estadisticas->getHandlerStats()['size_upload'] ?? 0) > 0;
            }]);
        if ($token = config('manodura.expo_access_token')) {
            $peticion = $peticion->withToken($token);
        }

        /** @var Response $respuesta */
        $respuesta = $peticion->post(self::URL, $lote);
        if (! $respuesta->successful()) {
            $this->registrar('Expo respondió '.$respuesta->status());

            return [true, []];
        }

        $cuerpo = $respuesta->json();
        if (is_array($cuerpo) && ! empty($cuerpo['errors'])) {
            $this->registrar('Expo rechazó el lote: '.json_encode($cuerpo['errors']));
        }
        $tickets = is_array($cuerpo) ? ($cuerpo['data'] ?? null) : null;
        // Los tickets llegan en el mismo orden que los mensajes; sin esa correspondencia no se puede asignar nada.
        if (! is_array($tickets) || count($tickets) !== count($lote)) {
            $this->registrar('Expo devolvió una respuesta inesperada');

            return [false, []];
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

        return [false, $invalidos];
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
