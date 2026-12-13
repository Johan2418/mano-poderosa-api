<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Reserva;
use App\Models\Usuario;
use App\Services\ReservasServicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Otra petición con la misma clave confirma su reserva entre la búsqueda y el INSERT de esta.
 *
 * Usa una segunda conexión real, así que los datos se confirman y se borran al final.
 * La prueba con procesos simultáneos está en scripts/prueba-concurrencia.php.
 */
class ReservasIdempotentesConcurrenciaTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private const CLAVE = '3f0c8a52-6f0e-4d0b-9a35-0c1d2e3f4a5b';

    private Cliente $cliente;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.otra' => config('database.connections.pgsql')]);
        $this->cliente = Cliente::factory()->create(['usuario_id' => Usuario::factory()->create()->id]);
        $this->producto = Producto::factory()->create(['precio' => 2, 'stock' => 5]);
    }

    protected function tearDown(): void
    {
        DB::connection('otra')->disconnect();
        DB::table('movimientos_stock')->where('producto_id', $this->producto->id)->delete();
        Reserva::where('cliente_id', $this->cliente->id)->delete();
        $this->producto->delete();
        $usuario = $this->cliente->usuario;
        $usuario->tokens()->delete();
        $this->cliente->delete();
        $usuario->delete();
        parent::tearDown();
    }

    public function test_el_choque_en_el_indice_devuelve_la_reserva_que_gano(): void
    {
        $ganadora = null;
        $buscada = false;
        DB::listen(function ($consulta) use (&$ganadora, &$buscada) {
            if ($consulta->connectionName === 'otra' || ! str_contains($consulta->sql, 'reservas')) {
                return;
            }
            $buscada = $buscada || str_contains($consulta->sql, '"clave_idempotencia" =');
            // La consulta de códigos en uso es la última antes del INSERT.
            if ($buscada && ! $ganadora && str_contains($consulta->sql, 'select "codigo"')) {
                $ganadora = DB::connection('otra')->table('reservas')->insertGetId([
                    'cliente_id' => $this->cliente->id, 'codigo' => '0000', 'vence_en' => now()->addDay(), 'clave_idempotencia' => self::CLAVE,
                ]);
            }
        });

        $this->comoCliente($this->cliente)->postJson('/api/v1/reservas', [
            'items' => [['productoId' => $this->producto->id, 'cantidad' => 2]], 'claveIdempotencia' => self::CLAVE,
        ])->assertOk()->assertJsonPath('reserva.id', $ganadora);

        $this->assertNotNull($ganadora, 'La otra petición no llegó a insertar.');
        $this->assertSame(1, Reserva::where('cliente_id', $this->cliente->id)->count());
        $this->assertSame(5, $this->producto->fresh()->stock);
    }

    /** Quien llama al servicio dentro de su propia transacción debe poder seguir usándola. */
    public function test_el_choque_no_deja_abortada_una_transaccion_externa(): void
    {
        $insertada = false;
        DB::listen(function ($consulta) use (&$insertada) {
            if (! $insertada && $consulta->connectionName !== 'otra' && str_contains($consulta->sql, 'select "codigo"')) {
                $insertada = true;
                DB::connection('otra')->table('reservas')->insert([
                    'cliente_id' => $this->cliente->id, 'codigo' => '0000', 'vence_en' => now()->addDay(), 'clave_idempotencia' => self::CLAVE,
                ]);
            }
        });

        $items = [['productoId' => $this->producto->id, 'cantidad' => 2]];
        [$reserva, $uno] = DB::transaction(fn () => [
            $this->app->make(ReservasServicio::class)->crear($this->cliente->usuario, $items, null, null, self::CLAVE),
            DB::scalar('select 1'),
        ]);

        $this->assertTrue($insertada);
        $this->assertFalse($reserva->wasRecentlyCreated);
        $this->assertSame(1, $uno);
    }
}
