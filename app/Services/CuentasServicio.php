<?php

namespace App\Services;

use App\Exceptions\ErrorApp;
use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\Usuario;
use App\Support\Dinero;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deuda y libro de movimientos de cada cliente.
 *
 * La deuda nunca se guarda: siempre se calcula sumando movimientos (cargos − pagos + ajustes).
 * Las sumas las hace PostgreSQL en NUMERIC y las comparaciones se hacen en centavos enteros.
 * Las correcciones se hacen con ajustes; nada se edita ni se borra.
 *
 * `anotar` y `verificarLimite` no abren transacción propia más allá de un savepoint: se pueden llamar
 * dentro de las transacciones de reservas, entregas y pagos, y dejan pasar sus errores.
 */
class CuentasServicio
{
    public function deuda(int $clienteId): float
    {
        return Dinero::numero($this->deudaEnCentavos($clienteId));
    }

    public function limiteDe(Cliente $cliente): float
    {
        return $cliente->limiteEfectivo();
    }

    /** Lanza LIMITE_CREDITO_SUPERADO si la deuda actual es mayor que el límite del cliente. */
    public function verificarLimite(int $clienteId): void
    {
        $cliente = Cliente::find($clienteId) ?? throw $this->noExiste();
        $deuda = $this->deudaEnCentavos($clienteId);
        $limite = $this->limiteDe($cliente);

        if ($deuda > Dinero::centavos($limite)) {
            throw ErrorApp::conflicto(
                'LIMITE_CREDITO_SUPERADO',
                'Tu deuda supera el límite de crédito. Paga para volver a reservar.',
                ['deuda' => Dinero::numero($deuda), 'limiteCredito' => $limite],
            );
        }
    }

    /** Agrega un movimiento al libro. `monto` ya viene redondeado a 2 decimales. */
    public function anotar(
        int $clienteId,
        string $tipo,
        float $monto,
        string $origen,
        ?string $referencia,
        ?string $descripcion,
        ?int $usuarioId,
    ): Movimiento {
        return DB::transaction(function () use ($clienteId, $tipo, $monto, $origen, $referencia, $descripcion, $usuarioId) {
            if (! Cliente::whereKey($clienteId)->exists()) {
                throw $this->noExiste();
            }

            return Movimiento::create([
                'cliente_id' => $clienteId,
                'tipo' => $tipo,
                // Texto con 2 decimales: no depende de cómo se escriba el float.
                'monto' => number_format(Dinero::centavos($monto) / 100, 2, '.', ''),
                'origen' => $origen,
                'referencia' => $referencia,
                'descripcion' => $descripcion,
                'creado_por' => $usuarioId,
            ]);
        });
    }

    public function anotarCargo(int $clienteId, float $monto, ?string $descripcion, Usuario $usuario): Movimiento
    {
        return $this->anotar($clienteId, 'cargo', $monto, 'manual', null, $descripcion ?? 'Cargo directo en mostrador', $usuario->id);
    }

    public function registrarAjuste(int $clienteId, float $monto, string $descripcion, Usuario $usuario): Movimiento
    {
        return $this->anotar($clienteId, 'ajuste', $monto, 'manual', null, $descripcion, $usuario->id);
    }

    /** El cliente con su deuda y correo (una sola consulta). */
    public function cliente(int $clienteId): Cliente
    {
        return Cliente::conDeuda()->whereKey($clienteId)->first() ?? throw $this->noExiste();
    }

    /** Movimientos del más reciente al más antiguo. @return Collection<int, Movimiento> */
    public function movimientos(int $clienteId): Collection
    {
        return Movimiento::where('cliente_id', $clienteId)->orderByDesc('creado_en')->orderByDesc('id')->get();
    }

    private function deudaEnCentavos(int $clienteId): int
    {
        return (int) Movimiento::where('cliente_id', $clienteId)
            ->selectRaw('COALESCE(SUM('.Movimiento::SQL_EFECTO.') * 100, 0)::bigint AS centavos')
            ->value('centavos');
    }

    private function noExiste(): ErrorApp
    {
        return ErrorApp::noEncontrado('El cliente no existe.');
    }
}
