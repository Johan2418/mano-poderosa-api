<?php

namespace App\Services;

use App\Exceptions\ErrorApp;
use App\Models\Pago;
use App\Models\Usuario;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Comprobantes de pago subidos por el cliente.
 *
 * Un comprobante no es un pago hasta que el administrador lo aprueba: recién entonces se anota el
 * movimiento "pago" y baja la deuda. Aprobar y rechazar bloquean la fila del pago antes de revisar
 * su estado, y el movimiento se anota en la misma transacción. Los avisos se envían ya confirmada.
 */
class PagosServicio
{
    /** El pago se carga siempre con el cliente (nombre y teléfono), en una sola consulta. */
    private const CLIENTE = 'cliente:id,nombre,telefono';

    public function __construct(
        private readonly CuentasServicio $cuentas,
        private readonly AvisosServicio $avisos,
        private readonly ArchivosServicio $archivos,
    ) {}

    /** El archivo y el pago se guardan juntos: si algo falla no queda un archivo huérfano. */
    public function subir(Usuario $usuario, ?UploadedFile $archivo, int $montoCentavos, ?string $nota): Pago
    {
        $this->archivos->verificar($archivo);
        $clienteId = $usuario->cliente?->id ?? throw ErrorApp::prohibido('Tu usuario no tiene un cliente asociado.');

        $id = DB::transaction(function () use ($usuario, $archivo, $clienteId, $montoCentavos, $nota) {
            $guardado = $this->archivos->guardar($archivo, $usuario, publico: false);

            return Pago::create([
                'cliente_id' => $clienteId,
                'monto' => sprintf('%d.%02d', intdiv($montoCentavos, 100), $montoCentavos % 100),
                'archivo_id' => $guardado->id,
                'nota' => $nota,
            ])->id;
        });

        $pago = $this->cargar($id);
        $this->avisos->avisarAdmins(
            'Nuevo comprobante',
            "{$pago->cliente->nombre} subió un comprobante por \${$this->texto($pago)}.",
            ['tipo' => 'pago_nuevo', 'pagoId' => $pago->id],
        );

        return $pago;
    }

    /**
     * El cliente ve solo los suyos (se ignora `$clienteId`; sin cliente asociado, ninguno);
     * el administrador, todos.
     *
     * @return Collection<int, Pago>
     */
    public function listar(Usuario $usuario, ?string $estado = null, ?int $clienteId = null): Collection
    {
        if ($usuario->rol === 'cliente') {
            $clienteId = $usuario->cliente?->id ?? -1;
        }

        return Pago::with(self::CLIENTE)
            ->when($clienteId, fn ($q) => $q->where('cliente_id', $clienteId))
            ->when($estado, fn ($q) => $q->where('estado', $estado))
            ->orderByDesc('creado_en')->orderByDesc('id')
            ->get();
    }

    /** El pago de otro cliente es 404, igual que uno inexistente. */
    public function obtener(int $id, Usuario $usuario): Pago
    {
        $pago = Pago::with(self::CLIENTE)->find($id);
        if (! $pago || ($usuario->rol === 'cliente' && $pago->cliente_id !== $usuario->cliente?->id)) {
            throw $this->noExiste();
        }

        return $pago;
    }

    public function aprobar(int $id, Usuario $usuario): Pago
    {
        $pago = DB::transaction(function () use ($id, $usuario) {
            $pago = $this->revisar($id, $usuario, ['estado' => 'aprobado', 'motivo_rechazo' => null]);
            $this->cuentas->anotar(
                $pago->cliente_id, 'pago', (float) $pago->monto, 'comprobante', (string) $id, "Comprobante #{$id} aprobado", $usuario->id,
            );

            return $pago;
        });

        $this->avisos->avisarCliente(
            $pago->cliente_id,
            'Tu pago fue aprobado',
            "Registramos tu pago de \${$this->texto($pago)}. ¡Gracias!",
            ['tipo' => 'pago_aprobado', 'pagoId' => $pago->id],
        );

        return $pago;
    }

    public function rechazar(int $id, Usuario $usuario, string $motivo): Pago
    {
        $pago = DB::transaction(fn () => $this->revisar($id, $usuario, ['estado' => 'rechazado', 'motivo_rechazo' => $motivo]));

        $this->avisos->avisarCliente(
            $pago->cliente_id,
            'Tu pago fue rechazado',
            "Motivo: {$motivo}",
            ['tipo' => 'pago_rechazado', 'pagoId' => $pago->id],
        );

        return $pago;
    }

    /** Con la fila bloqueada, una segunda revisión simultánea ve el estado ya cambiado. Va dentro de una transacción. */
    private function revisar(int $id, Usuario $usuario, array $cambios): Pago
    {
        $pago = Pago::lockForUpdate()->find($id) ?? throw $this->noExiste();
        if ($pago->estado !== 'por_aprobar') {
            throw ErrorApp::conflicto('PAGO_YA_REVISADO', "El pago ya fue {$pago->estado}.", ['estado' => $pago->estado]);
        }
        $pago->update($cambios + ['revisado_por' => $usuario->id, 'revisado_en' => now()]);

        return $pago->load(self::CLIENTE);
    }

    private function cargar(int $id): Pago
    {
        return Pago::with(self::CLIENTE)->findOrFail($id);
    }

    /** Monto con 2 decimales, como `toFixed(2)` de Node. */
    private function texto(Pago $pago): string
    {
        return number_format((float) $pago->monto, 2, '.', '');
    }

    private function noExiste(): ErrorApp
    {
        return ErrorApp::noEncontrado('El pago no existe.');
    }
}
