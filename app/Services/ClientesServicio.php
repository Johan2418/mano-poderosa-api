<?php

namespace App\Services;

use App\Exceptions\ErrorApp;
use App\Models\Cliente;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Gestión de clientes por el administrador.
 *
 * Un "cliente de mostrador" es un cliente sin usuario (usuario_id nulo); se vincula
 * automáticamente cuando se registra en la app con el mismo teléfono.
 */
class ClientesServicio
{
    public function __construct(private readonly CuentasServicio $cuentas) {}

    /** @return Collection<int, Cliente> */
    public function listar(?string $busqueda): Collection
    {
        $patron = $busqueda === null || $busqueda === '' ? null : "%$busqueda%";

        return Cliente::conDeuda()
            // Como en Node, % y _ de la búsqueda siguen siendo comodines de LIKE.
            ->when($patron !== null, fn ($q) => $q->where(
                fn ($q) => $q->whereRaw('clientes.nombre ILIKE ?', [$patron])->orWhereRaw('clientes.telefono LIKE ?', [$patron]),
            ))
            ->orderBy('clientes.nombre')->orderBy('clientes.id')
            ->get();
    }

    public function registrarMostrador(string $nombre, string $telefono, ?float $limiteCredito): Cliente
    {
        $telefono = Telefono::normalizar($telefono);
        $ocupado = fn () => ErrorApp::conflicto('TELEFONO_EN_USO', 'Ya existe un cliente con ese teléfono.');
        if (Cliente::where('telefono', $telefono)->exists()) {
            throw $ocupado();
        }

        try {
            $cliente = DB::transaction(fn () => Cliente::create([
                'nombre' => $nombre, 'telefono' => $telefono, 'limite_credito' => $limiteCredito,
            ]));
        } catch (UniqueConstraintViolationException) {
            // Otro registro con el mismo teléfono ganó la carrera entre la consulta y el INSERT.
            throw $ocupado();
        }

        return $this->cuentas->cliente($cliente->id);
    }

    /** Cliente con su deuda y el historial de movimientos. */
    public function detalle(int $id): Cliente
    {
        $cliente = $this->cuentas->cliente($id);

        return $cliente->setRelation('movimientos', $this->cuentas->movimientos($id));
    }

    /** `null` vuelve al límite por defecto. */
    public function actualizarLimite(int $id, ?float $limite): Cliente
    {
        $cliente = Cliente::find($id) ?? throw ErrorApp::noEncontrado('El cliente no existe.');
        $cliente->update(['limite_credito' => $limite]);

        return $this->cuentas->cliente($id);
    }
}
