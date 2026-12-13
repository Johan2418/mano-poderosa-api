<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Reserva;
use App\Models\Usuario;
use App\Services\ReservasServicio;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Usa una segunda conexión real, así que los datos se confirman y se borran al final. */
class ReservasConcurrenciaTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private Reserva $reserva;

    private Producto $producto;

    /** @var list<Usuario> */
    private array $usuarios = [];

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
        Usuario::whereKey(array_map(fn (Usuario $u) => $u->id, $this->usuarios))->delete();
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

    // --- la fila de la reserva se bloquea primero ---

    /** @return array<string, array{string}> */
    public static function operacionesConBloqueo(): array
    {
        return ['cancelar' => ['cancelar'], 'editar' => ['editar'], 'avanzar' => ['avanzar'], 'entregar' => ['entregar']];
    }

    /** Ejecuta la operación del servicio con una reserva en el estado que ella exige. */
    private function operar(string $operacion): void
    {
        $servicio = $this->app->make(ReservasServicio::class);
        $admin = Usuario::factory()->admin()->create();
        $duenio = Usuario::factory()->create();
        $this->usuarios = [$admin, $duenio];
        Cliente::whereKey($this->reserva->cliente_id)->update(['usuario_id' => $duenio->id]);
        $id = $this->reserva->id;

        match ($operacion) {
            'cancelar' => $servicio->cancelar($id, $admin),
            'editar' => $servicio->editar($id, $duenio->fresh(), [['productoId' => $this->producto->id, 'cantidad' => 1]], []),
            'avanzar' => $servicio->avanzar($id, $admin),
            'entregar' => $servicio->entregar($id, $admin, [
                'codigo' => $this->reserva->codigo, 'formaPago' => 'efectivo', 'montoPagado' => null, 'comprobanteArchivoId' => null,
            ]),
        };
    }

    #[DataProvider('operacionesConBloqueo')]
    public function test_cada_operacion_espera_el_bloqueo_de_la_fila_de_la_reserva(string $operacion): void
    {
        $this->reserva->update(['estado' => $operacion === 'entregar' ? 'Lista para retirar' : 'Pendiente']);
        $otra = DB::connection('otra');
        $otra->beginTransaction();
        $otra->select('SELECT id FROM reservas WHERE id = ? FOR UPDATE', [$this->reserva->id]);

        try {
            $this->operar($operacion);
            $this->fail("{$operacion} no esperó el bloqueo de la reserva.");
        } catch (QueryException $e) {
            // 55P03 = lock_not_available: se agotó lock_timeout esperando la fila.
            $this->assertSame('55P03', $e->errorInfo[0]);
            // Debe fallar el SELECT que bloquea la reserva, no un UPDATE posterior de la misma fila.
            $this->assertStringContainsString('for update', strtolower($e->getSql()));
            $this->assertStringContainsString('"reservas"', $e->getSql());
            $this->assertStringStartsWith('select', strtolower(ltrim($e->getSql())));
        } finally {
            $otra->rollBack();
        }

        $reserva = $this->reserva->fresh();
        $this->assertSame($operacion === 'entregar' ? 'Lista para retirar' : 'Pendiente', $reserva->estado);
        $this->assertSame(4, $this->producto->fresh()->stock);
        $this->assertSame(0, DB::table('movimientos')->where('cliente_id', $reserva->cliente_id)->count());
    }
}
