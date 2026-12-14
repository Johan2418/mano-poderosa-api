<?php

namespace App\Services;

use App\Exceptions\ErrorApp;
use App\Models\Reserva;
use App\Models\ReservaItem;
use App\Models\Usuario;
use App\Support\Dinero;
use App\Support\ErrorBaseDatos;
use App\Support\Fecha;
use App\Support\ReglasReserva;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Ciclo de vida de las reservas para retirar en el local.
 *
 * Pendiente → En preparación → Lista para retirar → Entregada; Cancelada y Vencida devuelven el stock.
 * Cada operación corre en una transacción. Orden de bloqueo, igual en todas para evitar bloqueos mutuos:
 * primero la reserva y después los productos por id ascendente.
 *
 * El código de retiro nunca se escribe en el log ni en los avisos.
 */
class ReservasServicio
{
    private const INTENTOS_CODIGO = 20;

    /** Reservas por pasada en el camino perezoso: caben en un solo lote de Expo aunque tengan dos dispositivos. */
    private const PEREZOSO_MAXIMO = 50;

    private const INDICE_CODIGO = 'idx_reservas_codigo_activo';

    private const INDICE_CLAVE = 'idx_reservas_clave_idempotencia';

    private const RELACIONES = ['cliente', 'items'];

    public function __construct(
        private readonly StockServicio $stock,
        private readonly CuentasServicio $cuentas,
        private readonly AvisosServicio $avisos,
        private readonly ArchivosServicio $archivos,
    ) {}

    // ---------- Consultas ----------

    /**
     * El cliente ve solo las suyas (se ignora `$clienteId`); el administrador, todas.
     *
     * @return Collection<int, Reserva>
     */
    public function listar(Usuario $usuario, ?string $estado = null, ?int $clienteId = null): Collection
    {
        $this->vencerSinFallar();
        if ($usuario->rol === 'cliente') {
            $clienteId = $this->exigirCliente($usuario);
        }

        return Reserva::with(self::RELACIONES)
            ->when($clienteId, fn ($q) => $q->where('cliente_id', $clienteId))
            ->when($estado, fn ($q) => $q->where('estado', $estado))
            ->orderByDesc('creada_en')->orderByDesc('id')
            ->get();
    }

    public function obtener(int $id, Usuario $usuario): Reserva
    {
        $this->vencerSinFallar();

        return $this->obtenerAutorizada($id, $usuario)->load(self::RELACIONES);
    }

    /** Busca la reserva y verifica que el usuario pueda verla (la de otro cliente es 404). */
    public function obtenerAutorizada(int $id, Usuario $usuario, bool $bloquear = false): Reserva
    {
        $reserva = Reserva::query()->when($bloquear, fn ($q) => $q->lockForUpdate())->find($id);
        if (! $reserva || ($usuario->rol === 'cliente' && $reserva->cliente_id !== $usuario->cliente?->id)) {
            throw ErrorApp::noEncontrado('La reserva no existe.');
        }

        return $reserva;
    }

    // ---------- Cliente: crear y editar ----------

    /**
     * Si el cliente ya usó `$clave`, devuelve la reserva original en su estado actual, sin apartar stock
     * ni avisar (`wasRecentlyCreated` es false). Se busca antes de cualquier regla: la app repite el
     * envío cuando no recibió la respuesta, y para entonces el stock, la deuda o la hora pueden haber cambiado.
     *
     * @param  list<array{productoId: int, cantidad: int}>  $items
     */
    public function crear(Usuario $usuario, array $items, ?string $nota, ?CarbonImmutable $horaRetiro, ?string $clave = null): Reserva
    {
        $clienteId = $this->exigirCliente($usuario);
        if ($original = $this->buscarPorClave($clienteId, $clave, $usuario)) {
            return $original;
        }
        $this->validarHoraRetiro($horaRetiro);

        try {
            $reserva = $this->apartar($usuario, $clienteId, $items, $nota, $horaRetiro, $clave);
        } catch (UniqueConstraintViolationException $e) {
            // Otra petición con la misma clave ganó la carrera. La transacción de esta ya se revirtió.
            return $this->buscarPorClave($clienteId, $clave, $usuario) ?? throw $this->sinDatos($e);
        }

        $total = number_format(Dinero::numero(ReglasReserva::totalEnCentavos($reserva->items)), 2, '.', '');
        $this->avisos->avisarAdmins(
            'Nuevo pedido',
            "{$reserva->cliente->nombre} reservó {$reserva->items->count()} producto(s) por \${$total}.",
            ['tipo' => 'reserva_nueva', 'reservaId' => $reserva->id],
        );

        return $reserva;
    }

    private function buscarPorClave(int $clienteId, ?string $clave, Usuario $usuario): ?Reserva
    {
        $id = $clave === null ? null : Reserva::where('cliente_id', $clienteId)->where('clave_idempotencia', $clave)->value('id');

        return $id === null ? null : $this->obtener($id, $usuario);
    }

    /** Crea la reserva y descuenta el stock: todo o nada. */
    private function apartar(
        Usuario $usuario, int $clienteId, array $items, ?string $nota, ?CarbonImmutable $horaRetiro, ?string $clave,
    ): Reserva {
        return DB::transaction(function () use ($usuario, $clienteId, $items, $nota, $horaRetiro, $clave) {
            $this->cuentas->verificarLimite($clienteId);
            $reserva = $this->insertarConCodigo([
                'cliente_id' => $clienteId,
                'estado' => ReglasReserva::PENDIENTE,
                'nota' => $nota,
                'hora_retiro' => $horaRetiro,
                'vence_en' => $this->vencimiento($horaRetiro ?? now()),
                'clave_idempotencia' => $clave,
            ]);

            $filas = [];
            foreach (ReglasReserva::agruparItems($items) as ['productoId' => $productoId, 'cantidad' => $cantidad]) {
                $producto = $this->stock->aplicarDelta(
                    $productoId, -$cantidad, 'reserva', "reserva {$reserva->id}", $usuario->id, exigirActivo: true,
                );
                $filas[] = $this->filaItem($reserva, $productoId, $producto->nombre, $producto->precio, $cantidad);
            }
            ReservaItem::insert($filas);

            return $reserva->load(self::RELACIONES);
        });
    }

    /**
     * Reemplaza los ítems y ajusta el stock por la diferencia.
     *
     * @param  list<array{productoId: int, cantidad: int}>  $items
     * @param  array{nota?: ?string, horaRetiro?: ?CarbonImmutable}  $cambios  Lo omitido se conserva; null lo borra.
     */
    public function editar(int $id, Usuario $usuario, array $items, array $cambios): Reserva
    {
        $this->validarHoraRetiro($cambios['horaRetiro'] ?? null);

        return DB::transaction(function () use ($id, $usuario, $items, $cambios) {
            $reserva = $this->obtenerAutorizada($id, $usuario, bloquear: true);
            if ($reserva->estado !== ReglasReserva::PENDIENTE) {
                throw ErrorApp::conflicto('RESERVA_NO_EDITABLE', 'Solo se puede editar una reserva Pendiente.', ['estado' => $reserva->estado]);
            }

            $anteriores = $reserva->items()->get()->keyBy('producto_id');
            $viejos = $anteriores->map(fn (ReservaItem $i) => ['productoId' => $i->producto_id, 'cantidad' => $i->cantidad])->all();
            $productos = [];
            foreach (ReglasReserva::calcularDiferencias($viejos, $items) as $productoId => $diferencia) {
                $productos[$productoId] = $this->stock->aplicarDelta(
                    $productoId, -$diferencia, 'edicion_reserva', "reserva {$id}", $usuario->id,
                    exigirActivo: $diferencia > 0, // devolver stock siempre se permite
                );
            }

            $filas = [];
            foreach (ReglasReserva::agruparItems($items) as ['productoId' => $productoId, 'cantidad' => $cantidad]) {
                // Los productos que ya estaban conservan el nombre y el precio copiados.
                $fuente = $anteriores[$productoId] ?? $productos[$productoId];
                $filas[] = $this->filaItem($reserva, $productoId, $fuente->nombre, $fuente->precio, $cantidad);
            }
            $reserva->items()->delete();
            ReservaItem::insert($filas);

            if (array_key_exists('nota', $cambios)) {
                $reserva->nota = $cambios['nota'];
            }
            if (array_key_exists('horaRetiro', $cambios)) {
                $reserva->hora_retiro = $cambios['horaRetiro'];
            }
            $reserva->vence_en = $this->vencimiento($reserva->hora_retiro ?? $reserva->creada_en);
            $reserva->touch(); // guarda todo y marca la edición aunque solo cambien los ítems

            return $reserva->load(self::RELACIONES);
        });
    }

    // ---------- Administrador: avanzar ----------

    /** Avanza un paso; `$esperado` confirma el destino que el administrador cree correcto. */
    public function avanzar(int $id, Usuario $usuario, ?string $esperado = null): Reserva
    {
        $reserva = DB::transaction(function () use ($id, $usuario, $esperado) {
            $reserva = $this->obtenerAutorizada($id, $usuario, bloquear: true);
            $siguiente = ReglasReserva::SIGUIENTE[$reserva->estado] ?? null;
            if ($siguiente === null || ($esperado !== null && $esperado !== $siguiente)) {
                throw $this->transicionInvalida(
                    "No se puede pasar de \"{$reserva->estado}\" a \"".($esperado ?? 'siguiente').'".',
                    $reserva,
                    ['siguientePermitido' => $siguiente],
                );
            }
            $reserva->update(['estado' => $siguiente]);

            return $reserva->load(self::RELACIONES);
        });

        if ($reserva->estado === ReglasReserva::LISTA) {
            $this->avisos->avisarCliente(
                $reserva->cliente_id,
                'Tu pedido está listo',
                "Tu reserva #{$reserva->id} está lista para retirar. Recuerda tu código.",
                ['tipo' => 'reserva_lista', 'reservaId' => $reserva->id],
            );
        }

        return $reserva;
    }

    // ---------- Cancelar ----------

    public function cancelar(int $id, Usuario $usuario): Reserva
    {
        return DB::transaction(function () use ($id, $usuario) {
            $reserva = $this->obtenerAutorizada($id, $usuario, bloquear: true);
            if (! in_array($reserva->estado, ReglasReserva::ACTIVOS, true)) {
                throw $this->transicionInvalida("La reserva ya está \"{$reserva->estado}\".", $reserva);
            }
            if ($usuario->rol === 'cliente' && ! in_array($reserva->estado, ReglasReserva::CANCELABLES_POR_CLIENTE, true)) {
                throw $this->transicionInvalida('Tu pedido ya está listo: solo el administrador puede cancelarlo.', $reserva);
            }
            $reserva->update(['estado' => ReglasReserva::CANCELADA, 'cancelada_por' => $usuario->id]);
            $this->devolverStock($reserva, 'cancelacion', $usuario->id);

            return $reserva->load(self::RELACIONES);
        });
    }

    // ---------- Entregar ----------

    /**
     * Entrega la reserva y registra el cargo y el pago en la misma transacción.
     * Orden de validación: estado, código, monto parcial y acceso al comprobante.
     *
     * @param  array{codigo: string, formaPago: string, montoPagado: ?float, comprobanteArchivoId: ?int}  $datos
     */
    public function entregar(int $id, Usuario $usuario, array $datos): Reserva
    {
        return DB::transaction(function () use ($id, $usuario, $datos) {
            // Con la fila bloqueada, una segunda entrega simultánea ve el estado ya cambiado.
            $reserva = $this->obtenerAutorizada($id, $usuario, bloquear: true);
            if ($reserva->estado !== ReglasReserva::LISTA) {
                throw $this->transicionInvalida('Solo se puede entregar una reserva "Lista para retirar".', $reserva);
            }
            if (! hash_equals($reserva->codigo, $datos['codigo'])) {
                throw ErrorApp::conflicto('CODIGO_INCORRECTO', 'El código de retiro no es correcto.');
            }

            $forma = $datos['formaPago'];
            $totalCentavos = ReglasReserva::totalEnCentavos($reserva->items()->get());
            $total = Dinero::numero($totalCentavos);
            if ($forma === 'parcial') {
                $pagado = $datos['montoPagado'];
                $centavos = $pagado === null ? 0 : Dinero::centavos($pagado);
                if ($centavos <= 0 || $centavos >= $totalCentavos) {
                    throw ErrorApp::validacion(
                        'En pago parcial el monto pagado debe ser mayor que 0 y menor que el total ('.number_format($total, 2, '.', '').').',
                        ['total' => $total],
                        'MONTO_PAGADO_INVALIDO',
                    );
                }
            }
            $comprobanteId = $datos['comprobanteArchivoId'];
            if ($comprobanteId) {
                $this->archivos->verificarAcceso($comprobanteId, $usuario);
            }

            ['cargo' => $cargo, 'pago' => $pago] = ReglasReserva::efectosDeEntrega($total, $forma, $datos['montoPagado']);
            // Condicionada al estado esperado (como el AND estado de Node): si no cambia ninguna fila, nada se guarda.
            $cambiadas = Reserva::whereKey($id)->where('estado', ReglasReserva::LISTA)->update([
                'estado' => ReglasReserva::ENTREGADA,
                'forma_pago' => $forma,
                'monto_pagado' => number_format($pago, 2, '.', ''),
                'comprobante_archivo_id' => $comprobanteId,
                'entregada_por' => $usuario->id,
                'entregada_en' => now(),
                Reserva::UPDATED_AT => now(),
            ]);
            if ($cambiadas === 0) {
                throw $this->transicionInvalida('Solo se puede entregar una reserva "Lista para retirar".', $reserva);
            }
            $reserva->refresh();

            $this->cuentas->anotar($reserva->cliente_id, 'cargo', $cargo, 'reserva', (string) $id, "Reserva #{$id} entregada", $usuario->id);
            if ($pago > 0) {
                $this->cuentas->anotar(
                    $reserva->cliente_id, 'pago', $pago, 'entrega', (string) $id, "Pago al retirar la reserva #{$id} ({$forma})", $usuario->id,
                );
            }

            return $reserva->load(self::RELACIONES);
        });
    }

    // ---------- Vencimiento ----------

    /**
     * Vence las reservas activas cuyo plazo pasó: devuelve el stock y no genera cargo.
     *
     * Cada una va en su propia transacción: si una falla se registra y las demás siguen.
     * Devuelve cuántas venció.
     */
    public function vencerExpiradas(): int
    {
        $ids = $this->expiradas()->orderBy('id')->pluck('id');

        return $ids->filter(function (int $id) {
            try {
                return DB::transaction(fn () => $this->vencer($id));
            } catch (Throwable $e) {
                Log::error("[vencimiento] No se pudo vencer la reserva {$id}: ".ErrorBaseDatos::ocultarValores($e)->getMessage());

                return false;
            }
        })->count();
    }

    /** La condición se vuelve a comprobar con la fila bloqueada; si otra petición la tiene tomada, se salta. */
    private function vencer(int $id): bool
    {
        $reserva = $this->expiradas()->whereKey($id)->lock('for update skip locked')->first();
        if (! $reserva) {
            return false;
        }
        $reserva->update(['estado' => ReglasReserva::VENCIDA]);
        $this->devolverStock($reserva, 'vencimiento', null);

        return true;
    }

    private function expiradas()
    {
        return Reserva::whereIn('estado', ReglasReserva::ACTIVOS)->where('vence_en', '<=', now());
    }

    /**
     * Antes de consultar: un fallo al vencer no debe impedir ver las reservas.
     *
     * Los avisos de "por vencer" salen después de enviar la respuesta (el envío a Expo es una
     * llamada HTTP). Con nombre: aunque se pida varias veces en la misma petición, corre una vez.
     */
    private function vencerSinFallar(): void
    {
        try {
            $this->vencerExpiradas();
        } catch (Throwable $e) {
            Log::error('[vencimiento] Falló el vencimiento previo a la consulta: '.ErrorBaseDatos::ocultarValores($e)->getMessage());
        }
        defer(fn () => $this->avisarPorVencerSinFallar(), 'avisar-reservas-por-vencer');
    }

    // ---------- Aviso antes del vencimiento ----------

    /**
     * Avisa a los clientes cuyas reservas activas vencen en menos de AVISO_RESERVA_HORAS_ANTES horas.
     * Devuelve cuántas avisó.
     *
     * Un solo aviso por reserva: antes de enviar se marcan con un UPDATE condicionado a que sigan sin
     * marcar y activas. Si dos procesos llegan a la vez, PostgreSQL vuelve a evaluar la condición en
     * el segundo y no cambia esas filas, así que ese no las envía.
     *
     * Todos los avisos de la pasada van juntos, en lotes de hasta 100 mensajes. Los que seguro no
     * llegaron a Expo (sin conexión o lote rechazado) se desmarcan para la próxima pasada; un corte a
     * mitad de envío deja la marca, porque Expo pudo recibirlo y reintentar lo duplicaría.
     *
     * @param  bool  $perezoso  Dentro de una petición: a lo sumo PEREZOSO_MAXIMO reservas y tiempos cortos.
     */
    public function avisarPorVencer(bool $perezoso = false): int
    {
        $horas = (int) config('manodura.aviso_reserva_horas_antes');
        if ($horas <= 0) {
            return 0;
        }
        $ahora = now();
        // Solo las de clientes con algún dispositivo registrado: las demás no se marcan ni ocupan el tope,
        // y se avisan en la primera pasada después de que el cliente registre su token.
        $ids = $this->porAvisar($ahora, $horas)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('push_tokens')
                ->join('clientes', 'clientes.usuario_id', '=', 'push_tokens.usuario_id')
                ->whereColumn('clientes.id', 'reservas.cliente_id'))
            ->orderBy('vence_en')->orderBy('id')
            ->when($perezoso, fn ($q) => $q->limit(self::PEREZOSO_MAXIMO))
            ->pluck('id')->all();
        if ($ids === []) {
            return 0;
        }

        // Las mismas condiciones que porAvisar(), en una sola sentencia que devuelve lo que marcó.
        // No toca actualizada_en: la marca no cuenta como edición.
        $lista = fn (array $valores) => implode(', ', array_fill(0, count($valores), '?'));
        $marcadas = DB::select(
            'update reservas set aviso_vencimiento_en = ?
             where id in ('.$lista($ids).') and estado in ('.$lista(ReglasReserva::ACTIVOS).')
               and aviso_vencimiento_en is null and vence_en > ? and vence_en < ?
             returning id, cliente_id, vence_en',
            [$ahora, ...$ids, ...ReglasReserva::ACTIVOS, $ahora, $ahora->copy()->addHours($horas)],
        );

        $avisos = [];
        foreach ($marcadas as $fila) {
            $avisos[$fila->id] = [
                'clienteId' => $fila->cliente_id,
                'titulo' => 'Tu pedido está por vencer',
                'cuerpo' => "Tu reserva #{$fila->id} vence {$this->cuando(CarbonImmutable::parse($fila->vence_en))}. Retírala antes de esa hora o se liberarán los productos.",
                'datos' => ['tipo' => 'reserva_por_vencer', 'reservaId' => $fila->id],
            ];
        }
        $noLlegaron = $avisos === [] ? [] : $this->avisos->avisarClientes($avisos, rapido: $perezoso);
        if ($noLlegaron !== []) {
            Reserva::whereIn('id', $noLlegaron)->where('aviso_vencimiento_en', $ahora)->toBase()->update(['aviso_vencimiento_en' => null]);
        }

        return count($avisos) - count($noLlegaron);
    }

    public function avisarPorVencerSinFallar(): void
    {
        try {
            $this->avisarPorVencer(perezoso: true);
        } catch (Throwable $e) {
            Log::error('[vencimiento] Falló el aviso de reservas por vencer: '.ErrorBaseDatos::ocultarValores($e)->getMessage());
        }
    }

    private function porAvisar(CarbonInterface $ahora, int $horas)
    {
        return Reserva::whereIn('estado', ReglasReserva::ACTIVOS)
            ->whereNull('aviso_vencimiento_en')
            ->where('vence_en', '>', $ahora)
            ->where('vence_en', '<', $ahora->copy()->addHours($horas));
    }

    /** "hoy a las 18:30" o "el 14/12 a las 00:30", en la hora de la tienda. */
    private function cuando(CarbonInterface $vence): string
    {
        $local = Fecha::enTienda($vence);
        $dia = $local->toDateString() === Fecha::hoyEnTienda() ? 'hoy' : 'el '.$local->format('d/m');

        return "{$dia} a las {$local->format('H:i')}";
    }

    // ---------- Código de retiro ----------

    /** Inserta con un código libre; si otra petición lo toma a la vez, reintenta con otro (savepoint). */
    private function insertarConCodigo(array $datos): Reserva
    {
        $enUso = Reserva::whereIn('estado', ReglasReserva::ACTIVOS)->pluck('codigo')->flip()->all();
        for ($intento = 0; $intento < self::INTENTOS_CODIGO; $intento++) {
            $codigo = $this->elegirCodigo($enUso);
            try {
                return DB::transaction(fn () => Reserva::create($datos + ['codigo' => $codigo]));
            } catch (PDOException $e) {
                if (ErrorBaseDatos::repiteEnIndice($e, self::INDICE_CLAVE)) {
                    throw $e; // crear() lo convierte en la reserva existente; nunca llega al registro
                }
                if (! ErrorBaseDatos::repiteEnIndice($e, self::INDICE_CODIGO)) {
                    throw $this->sinDatos($e);
                }
                $enUso[$codigo] = true;
            }
        }
        throw ErrorApp::conflicto('CODIGO_NO_DISPONIBLE', 'No se pudo generar un código de retiro. Intenta de nuevo.');
    }

    /** @param array<array-key, mixed> $enUso Códigos activos, como claves. */
    protected function elegirCodigo(array $enUso): string
    {
        $codigo = ReglasReserva::generarCodigo();
        for ($i = 0; isset($enUso[$codigo]) && $i < 50; $i++) {
            $codigo = ReglasReserva::generarCodigo();
        }

        return $codigo;
    }

    /**
     * El mismo error sin los valores insertados: el mensaje original incluiría el código en el log.
     * Conserva el SQLSTATE y el nombre de la restricción, que no son datos del usuario.
     */
    private function sinDatos(PDOException $e): QueryException
    {
        // Un DeadlockException no trae errorInfo propio: el SQLSTATE está en la excepción que envuelve.
        $actual = $e;
        while ($actual && ! isset($actual->errorInfo[0])) {
            $actual = $actual->getPrevious();
        }
        $info = $actual->errorInfo ?? [];
        $estado = (string) ($info[0] ?? $e->getCode());
        $restriccion = preg_match('/constraint "(\w{1,63})"/', (string) ($info[2] ?? ''), $m) ? " ({$m[1]})" : '';
        $previa = new PDOException("SQLSTATE[{$estado}]: no se pudo insertar la reserva{$restriccion} (valores omitidos).");
        $previa->errorInfo = [$estado, null, null];

        return new QueryException(DB::getDefaultConnection(), 'insert into "reservas"', [], $previa);
    }

    // ---------- Auxiliares ----------

    private function devolverStock(Reserva $reserva, string $motivo, ?int $usuarioId): void
    {
        foreach ($reserva->items()->get()->sortBy('producto_id') as $item) {
            $this->stock->aplicarDelta($item->producto_id, $item->cantidad, $motivo, "reserva {$reserva->id}", $usuarioId);
        }
    }

    private function filaItem(Reserva $reserva, int $productoId, string $nombre, float $precio, int $cantidad): array
    {
        return [
            'reserva_id' => $reserva->id,
            'producto_id' => $productoId,
            'nombre' => $nombre,
            'precio' => $precio,
            'cantidad' => $cantidad,
        ];
    }

    private function exigirCliente(Usuario $usuario): int
    {
        return $usuario->cliente?->id ?? throw ErrorApp::prohibido('Tu usuario no tiene un cliente asociado.');
    }

    private function validarHoraRetiro(?CarbonImmutable $horaRetiro): void
    {
        if ($horaRetiro && $horaRetiro->lt(now()->subSeconds(60))) {
            throw ErrorApp::validacion('La hora de retiro no puede estar en el pasado.', codigo: 'HORA_RETIRO_INVALIDA');
        }
    }

    private function vencimiento(CarbonInterface $desde): CarbonInterface
    {
        return $desde->copy()->addHours(config('manodura.reserva_horas_vencimiento'));
    }

    private function transicionInvalida(string $mensaje, Reserva $reserva, array $detalles = []): ErrorApp
    {
        return ErrorApp::conflicto('TRANSICION_INVALIDA', $mensaje, ['estadoActual' => $reserva->estado] + $detalles);
    }
}
