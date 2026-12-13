<?php

namespace Tests;

use App\Models\Cliente;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Auth;

abstract class TestCase extends BaseTestCase
{
    /** Autentica la siguiente petición con un token real de un administrador. */
    protected function comoAdmin(): static
    {
        return $this->conToken(Usuario::factory()->admin()->create());
    }

    /** Autentica como el usuario de un cliente (se crea uno nuevo si no se indica). */
    protected function comoCliente(?Cliente $cliente = null): static
    {
        $cliente ??= Cliente::factory()->create();
        $usuario = $cliente->usuario ?? Usuario::factory()->create();
        if ($cliente->usuario_id !== $usuario->id) {
            $cliente->update(['usuario_id' => $usuario->id]);
        }

        return $this->conToken($usuario);
    }

    private function conToken(Usuario $usuario): static
    {
        // El guard recuerda al usuario de la petición anterior; cada token debe resolverse de nuevo.
        Auth::forgetGuards();

        return $this->withToken($usuario->createToken('app')->plainTextToken);
    }
}
