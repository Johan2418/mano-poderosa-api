<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\PushToken;
use App\Models\Reserva;
use App\Models\Usuario;
use App\Services\ProductosServicio;
use App\Services\ReservasServicio;
use App\Support\Fecha;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Otro proceso envía el mismo aviso entre la consulta y la marca de este: solo uno lo envía.
 *
 * Usa una segunda conexión real, así que los datos se confirman y se borran al final.
 */
class AvisosVencimientoConcurrenciaTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private Usuario $admin;

    private Cliente $cliente;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.otra' => config('database.connections.pgsql')]);
        config(['manodura.aviso_reserva_horas_antes' => 3, 'manodura.dias_aviso_vencimiento' => 7]);
        $this->admin = Usuario::factory()->admin()->create();
        PushToken::create(['usuario_id' => $this->admin->id, 'token' => 'ExponentPushToken[admin]']);
        $this->cliente = Cliente::factory()->create(['usuario_id' => Usuario::factory()->create()->id]);
        PushToken::create(['usuario_id' => $this->cliente->usuario_id, 'token' => 'ExponentPushToken[cliente]']);
        $this->producto = Producto::factory()->create(['stock' => 3, 'fecha_vencimiento' => Fecha::hoyEnTienda()]);
        Http::fake(['*' => fn (Request $p) => Http::response(['data' => array_fill(0, count($p->data()), ['status' => 'ok'])])]);
    }

    protected function tearDown(): void
    {
        DB::connection('otra')->disconnect();
        DB::table('avisos_diarios')->delete();
        Reserva::where('cliente_id', $this->cliente->id)->delete();
        $this->producto->delete();
        $usuario = $this->cliente->usuario;
        $this->cliente->delete();
        PushToken::query()->delete();
        $usuario->delete();
        $this->admin->delete();
        parent::tearDown();
    }

    public function test_el_aviso_diario_lo_envia_solo_el_proceso_que_marca_el_dia(): void
    {
        $marcada = false;
        DB::listen(function ($consulta) use (&$marcada) {
            if (! $marcada && $consulta->connectionName !== 'otra' && str_contains($consulta->sql, '"fecha_vencimiento" <=')) {
                $marcada = true;
                DB::connection('otra')->table('avisos_diarios')->insert([
                    'tipo' => ProductosServicio::AVISO_POR_VENCER, 'dia' => Fecha::hoyEnTienda(), 'enviado_en' => now(),
                ]);
            }
        });

        $this->assertFalse($this->app->make(ProductosServicio::class)->avisarPorVencer());

        $this->assertTrue($marcada, 'El otro proceso no llegó a marcar el día.');
        Http::assertNothingSent();
    }

    public function test_la_marca_de_un_dia_anterior_no_impide_el_aviso_de_hoy(): void
    {
        DB::connection('otra')->table('avisos_diarios')->insert([
            'tipo' => ProductosServicio::AVISO_POR_VENCER, 'dia' => '2000-01-01', 'enviado_en' => now(),
        ]);

        $this->assertTrue($this->app->make(ProductosServicio::class)->avisarPorVencer());
        $this->assertFalse($this->app->make(ProductosServicio::class)->avisarPorVencer());
        Http::assertSentCount(1);
    }

    public function test_el_aviso_de_una_reserva_lo_envia_solo_el_proceso_que_la_marca(): void
    {
        $reserva = Reserva::factory()->create(['cliente_id' => $this->cliente->id, 'vence_en' => now()->addHour()]);
        $marcada = false;
        DB::listen(function ($consulta) use (&$marcada, $reserva) {
            if (! $marcada && $consulta->connectionName !== 'otra' && str_starts_with($consulta->sql, 'select')
                && str_contains($consulta->sql, '"aviso_vencimiento_en" is null')) {
                $marcada = true;
                DB::connection('otra')->table('reservas')->where('id', $reserva->id)->update(['aviso_vencimiento_en' => now()]);
            }
        });

        $this->assertSame(0, $this->app->make(ReservasServicio::class)->avisarPorVencer());

        $this->assertTrue($marcada, 'El otro proceso no llegó a marcar la reserva.');
        Http::assertNothingSent();
    }

    public function test_si_la_reserva_se_entrega_entre_la_consulta_y_la_marca_no_avisa(): void
    {
        $reserva = Reserva::factory()->create(['cliente_id' => $this->cliente->id, 'estado' => 'Lista para retirar', 'vence_en' => now()->addHour()]);
        $entregada = false;
        DB::listen(function ($consulta) use (&$entregada, $reserva) {
            if (! $entregada && $consulta->connectionName !== 'otra' && str_starts_with($consulta->sql, 'select')
                && str_contains($consulta->sql, '"aviso_vencimiento_en" is null')) {
                $entregada = true;
                DB::connection('otra')->table('reservas')->where('id', $reserva->id)->update(['estado' => 'Entregada']);
            }
        });

        $this->assertSame(0, $this->app->make(ReservasServicio::class)->avisarPorVencer());

        $this->assertTrue($entregada);
        Http::assertNothingSent();
        $this->assertNull($reserva->fresh()->aviso_vencimiento_en);
    }
}
