<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Pdo\Pgsql;
use Tests\TestCase;

/** Lo que hace lento el login en un servidor con poca CPU y la base en otra región. */
class LoginRendimientoTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $clave): void
    {
        $this->postJson('/api/v1/auth/login', ['correo' => 'ana@mitienda.com', 'clave' => $clave]);
    }

    public function test_el_login_hace_pocas_consultas(): void
    {
        Usuario::factory()->create(['correo' => 'ana@mitienda.com', 'clave_hash' => Hash::make('secreta1')]);
        $consultas = [];
        DB::listen(function ($q) use (&$consultas) {
            $consultas[] = $q->sql;
        });

        // Las pruebas usan la caché en memoria: aquí no cuentan las del límite de intentos.
        $this->login('incorrecta');
        $this->assertCount(1, $consultas, implode("\n", $consultas)); // buscar el usuario

        $consultas = [];
        $this->login('secreta1');
        // Buscar el usuario, crear el token y leer su cliente (clienteId de la respuesta).
        $this->assertCount(3, $consultas, implode("\n", $consultas));
    }

    public function test_postgresql_ejecuta_cada_consulta_en_una_sola_ida_y_vuelta(): void
    {
        // Sin PREPARE/DEALLOCATE aparte: con la base en otra región, cada ida y vuelta cuesta decenas de ms.
        $this->assertTrue(config('database.connections.pgsql.options')[Pgsql::ATTR_DISABLE_PREPARES]);
    }
}
