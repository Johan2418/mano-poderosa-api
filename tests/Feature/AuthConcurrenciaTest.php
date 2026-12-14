<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Otra petición cambia la clave mientras esta inicia sesión o la cambia.
 *
 * Usa una segunda conexión real, así que los datos se confirman y se borran al final.
 */
class AuthConcurrenciaTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private Usuario $ana;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.otra' => config('database.connections.pgsql')]);
        $this->ana = Usuario::factory()->create(['correo' => 'ana@mitienda.com', 'clave_hash' => Hash::make('secreta1')]);
    }

    protected function tearDown(): void
    {
        DB::connection('otra')->disconnect();
        $this->ana->tokens()->delete();
        $this->ana->delete();
        parent::tearDown();
    }

    /** Justo antes de que esta conexión bloquee la fila del usuario, la otra cambia la clave y confirma. */
    private function cambiarClaveAntesDelBloqueo(): \Closure
    {
        $cambiada = false;
        DB::beforeExecuting(function (string $sql, array $valores, $conexion) use (&$cambiada) {
            if (! $cambiada && $conexion->getName() !== 'otra' && str_contains($sql, 'usuarios') && str_contains($sql, 'for update')) {
                $cambiada = true;
                DB::connection('otra')->table('usuarios')->where('id', $this->ana->id)->update(['clave_hash' => Hash::make('cambiada')]);
            }
        });

        return function () use (&$cambiada) {
            $this->assertTrue($cambiada, 'La otra conexión no llegó a cambiar la clave.');
        };
    }

    private function login(string $clave)
    {
        return $this->postJson('/api/v1/auth/login', ['correo' => 'ana@mitienda.com', 'clave' => $clave]);
    }

    public function test_si_la_clave_cambia_durante_el_login_no_se_emite_el_token(): void
    {
        $comprobar = $this->cambiarClaveAntesDelBloqueo();

        $this->login('secreta1')->assertUnauthorized()->assertJsonPath('error.codigo', 'NO_AUTENTICADO');

        $comprobar();
        $this->assertSame(0, $this->ana->tokens()->count());
    }

    public function test_el_rehash_del_login_no_pisa_una_clave_cambiada_a_la_vez(): void
    {
        config(['hashing.bcrypt.rounds' => 5]); // el hash guardado (4 rondas) necesita rehacerse
        Hash::forgetDrivers();
        $comprobar = $this->cambiarClaveAntesDelBloqueo();

        $this->login('secreta1')->assertUnauthorized();

        $comprobar();
        $this->assertTrue(Hash::check('cambiada', $this->ana->fresh()->clave_hash), 'La clave nueva se conserva.');
        $this->assertSame(0, $this->ana->tokens()->count());
    }

    public function test_sin_cambios_simultaneos_el_rehash_se_guarda(): void
    {
        config(['hashing.bcrypt.rounds' => 5]);
        Hash::forgetDrivers();

        $this->login('secreta1')->assertOk();

        $this->assertSame(5, password_get_info($this->ana->fresh()->clave_hash)['options']['cost']);
    }

    public function test_si_la_clave_cambia_mientras_se_cambia_la_actual_ya_no_vale(): void
    {
        $token = $this->ana->createToken('app')->plainTextToken;
        $comprobar = $this->cambiarClaveAntesDelBloqueo();

        $this->withToken($token)->postJson('/api/v1/auth/clave', ['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave'])
            ->assertStatus(400)->assertJsonPath('error.detalles.0.campo', 'claveActual');

        $comprobar();
        $this->assertTrue(Hash::check('cambiada', $this->ana->fresh()->clave_hash));
    }
}
