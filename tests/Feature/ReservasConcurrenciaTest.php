<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Reserva;
use App\Services\ReservasServicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Usa una segunda conexión real, así que los datos se confirman y se borran al final. */
class ReservasConcurrenciaTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private Reserva $reserva;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.otra' => config('database.connections.pgsql')]);
        $this->producto = Producto::factory()->create(['stock' => 4]);
        $this->reserva = Reserva::factory()->create(['vence_en' => now()->subMinute()]);
        $this->reserva->items()->create(['producto_id' => $this->producto->id, 'nombre' => 'Agua', 'precio' => 1, 'cantidad' => 2]);
        // Si algo esperara un bloqueo, fallaría en vez de colgar la prueba.
        DB::statement("SET lock_timeout = '1s'");
    }

    protected function tearDown(): void
    {
        DB::connection('otra')->disconnect();
        DB::statement('SET lock_timeout = 0');
        DB::table('movimientos_stock')->where('producto_id', $this->producto->id)->delete();
        $this->reserva->delete();
        $this->producto->delete();
        Cliente::whereKey($this->reserva->cliente_id)->delete();
        parent::tearDown();
    }

    public function test_vencer_se_salta_la_reserva_que_otra_transaccion_tiene_tomada(): void
    {
        $servicio = $this->app->make(ReservasServicio::class);
        $otra = DB::connection('otra');
        $otra->beginTransaction();
        $otra->select('SELECT id FROM reservas WHERE id = ? FOR UPDATE', [$this->reserva->id]);

        $this->assertSame(0, $servicio->vencerExpiradas());
        $this->assertSame('Pendiente', $this->reserva->fresh()->estado);

        $otra->rollBack();
        $this->assertSame(1, $servicio->vencerExpiradas());
        $this->assertSame(6, $this->producto->fresh()->stock);
    }

    public function test_vencer_vuelve_a_comprobar_el_estado_con_la_reserva_bloqueada(): void
    {
        $otra = DB::connection('otra');
        $hecho = false;
        // Otra petición la cancela justo después de que se eligió como candidata.
        DB::listen(function ($consulta) use ($otra, &$hecho) {
            if (! $hecho && $consulta->connectionName !== 'otra' && str_contains($consulta->sql, '"vence_en" <=')) {
                $hecho = true;
                $otra->table('reservas')->where('id', $this->reserva->id)->update(['estado' => 'Cancelada']);
            }
        });

        $this->assertSame(0, $this->app->make(ReservasServicio::class)->vencerExpiradas());
        $this->assertTrue($hecho);
        $this->assertSame('Cancelada', $this->reserva->fresh()->estado);
        $this->assertSame(4, $this->producto->fresh()->stock);
    }
}
