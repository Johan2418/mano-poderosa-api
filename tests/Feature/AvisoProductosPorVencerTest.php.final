<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\PushToken;
use App\Models\Usuario;
use App\Services\ProductosServicio;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/** Aviso diario al administrador de los productos por vencer. */
class AvisoProductosPorVencerTest extends TestCase
{
    use RefreshDatabase;

    private const EXPO = 'https://exp.host/--/api/v2/push/send';

    protected function setUp(): void
    {
        parent::setUp();
        config(['manodura.tienda_zona_horaria' => 'America/Guayaquil', 'manodura.dias_aviso_vencimiento' => 7]);
        // 13 de diciembre, 10:00 en Guayaquil (UTC-5).
        $this->travelTo('2026-12-13T15:00:00Z');
        PushToken::create(['usuario_id' => Usuario::factory()->admin()->create()->id, 'token' => 'ExponentPushToken[admin]']);
        PushToken::create(['usuario_id' => Usuario::factory()->create()->id, 'token' => 'ExponentPushToken[cliente]']);
    }

    private function servicio(): ProductosServicio
    {
        return $this->app->make(ProductosServicio::class);
    }

    private function producto(string $nombre, ?string $vence, int $stock = 5, bool $activo = true): Producto
    {
        return Producto::factory()->create(['nombre' => $nombre, 'fecha_vencimiento' => $vence, 'stock' => $stock, 'activo' => $activo]);
    }

    private function fakeExpo(): void
    {
        Http::fake([self::EXPO => fn (Request $p) => Http::response(['data' => array_fill(0, count($p->data()), ['status' => 'ok'])])]);
    }

    /** @return list<array> Mensajes enviados a Expo. */
    private function enviados(): array
    {
        return Http::recorded()->flatMap(fn ($par) => json_decode($par[0]->body(), true))->all();
    }

    public function test_avisa_solo_a_los_administradores_por_los_activos_con_stock_que_vencen_pronto(): void
    {
        $this->fakeExpo();
        $this->producto('Leche', '2026-12-12');           // venció ayer: el más próximo
        $this->producto('Yogur', '2026-12-20');           // vence justo al límite de 7 días
        $this->producto('Queso', '2026-12-21');           // fuera del límite
        $this->producto('Pan', '2026-12-14', stock: 0);   // sin stock
        $this->producto('Jamón', '2026-12-14', activo: false);
        $this->producto('Arroz', null);

        $this->assertTrue($this->servicio()->avisarPorVencer());

        $this->assertSame([[
            'to' => 'ExponentPushToken[admin]',
            'sound' => 'default',
            'channelId' => 'default',
            'title' => 'Productos por vencer',
            'body' => '2 producto(s) por vencer o vencidos. El más próximo: Leche, venció ayer.',
            'data' => ['tipo' => 'productos_por_vencer', 'cantidad' => 2],
        ]], $this->enviados());
    }

    public function test_sin_productos_por_vencer_no_avisa_ni_marca_el_dia(): void
    {
        $this->fakeExpo();
        $this->producto('Queso', '2026-12-30');
        $this->producto('Pan', '2026-12-14', stock: 0);
        $this->producto('Jamón', '2026-12-14', activo: false);

        $this->assertFalse($this->servicio()->avisarPorVencer());
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('avisos_diarios')->count());

        // Uno que entra en el plazo ese mismo día todavía se avisa.
        $this->producto('Yogur', '2026-12-15');
        $this->assertTrue($this->servicio()->avisarPorVencer());
        $this->assertSame('1 producto(s) por vencer o vencidos. El más próximo: Yogur, vence en 2 días.', $this->enviados()[0]['body']);
    }

    public function test_no_repite_el_aviso_el_mismo_dia_y_vuelve_al_dia_siguiente(): void
    {
        $this->fakeExpo();
        $this->producto('Leche', '2026-12-15');

        $this->assertTrue($this->servicio()->avisarPorVencer());
        $this->travelTo('2026-12-14T04:59:00Z'); // 23:59 del 13 en la tienda: todavía es el mismo día
        $this->assertFalse($this->servicio()->avisarPorVencer());
        Http::assertSentCount(1);

        $this->travelTo('2026-12-14T05:00:00Z'); // 00:00 del 14 en la tienda
        $this->assertTrue($this->servicio()->avisarPorVencer());
        Http::assertSentCount(2);
        $this->assertSame('1 producto(s) por vencer o vencidos. El más próximo: Leche, vence mañana.', $this->enviados()[1]['body']);
        $this->assertSame('2026-12-14', DB::table('avisos_diarios')->value('dia'));
    }

    public function test_el_texto_de_los_dias(): void
    {
        $this->assertSame(
            ['venció hace 3 días', 'venció ayer', 'vence hoy', 'vence mañana', 'vence en 5 días'],
            array_map(ProductosServicio::textoDias(...), [-3, -1, 0, 1, 5]),
        );
    }

    public function test_el_plazo_sale_de_la_configuracion(): void
    {
        $this->fakeExpo();
        config(['manodura.dias_aviso_vencimiento' => 0]);
        $this->producto('Yogur', '2026-12-14');
        $this->assertFalse($this->servicio()->avisarPorVencer());

        $this->producto('Leche', '2026-12-13');
        $this->assertTrue($this->servicio()->avisarPorVencer());
        $this->assertSame(['tipo' => 'productos_por_vencer', 'cantidad' => 1], $this->enviados()[0]['data']);
    }

    // --- forma perezosa ---

    public function test_el_administrador_que_consulta_el_inventario_dispara_el_aviso_y_el_cliente_no(): void
    {
        $this->fakeExpo();
        $this->producto('Leche', '2026-12-15');

        $this->comoCliente()->getJson('/api/v1/productos')->assertOk();
        Http::assertNothingSent();

        $this->comoAdmin()->getJson('/api/v1/productos')->assertOk()->assertJsonPath('productos.0.diasParaVencer', 2);
        $this->comoAdmin()->getJson('/api/v1/productos?incluirInactivos=true')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_si_expo_no_recibio_nada_el_inventario_se_lista_igual_y_se_reintenta(): void
    {
        $sinRed = true;
        $opciones = [];
        Http::fake([self::EXPO => function (Request $p, array $o) use (&$sinRed, &$opciones) {
            $opciones[] = $o;
            if ($sinRed) {
                throw new ConnectionException('sin red');
            }

            return Http::response(['data' => [['status' => 'ok']]]);
        }]);
        $this->producto('Leche', '2026-12-15');

        $this->comoAdmin()->getJson('/api/v1/productos')->assertOk()->assertJsonCount(1, 'productos');
        $this->assertSame('2026-12-12', DB::table('avisos_diarios')->value('dia'), 'La marca de hoy se deshace.');
        $this->assertSame([2, 4], [$opciones[0]['connect_timeout'], $opciones[0]['timeout']]);

        $sinRed = false;
        $this->comoAdmin()->getJson('/api/v1/productos')->assertOk();
        $this->comoAdmin()->getJson('/api/v1/productos')->assertOk();
        $this->assertCount(2, $opciones, 'Se reintenta una vez y, ya enviado, no se repite.');
        $this->assertSame('2026-12-13', DB::table('avisos_diarios')->value('dia'));
    }

    public function test_si_no_se_sabe_si_expo_lo_recibio_no_se_repite(): void
    {
        Http::fake([self::EXPO => Http::response('no es json')]);
        $this->producto('Leche', '2026-12-15');

        $this->assertTrue($this->servicio()->avisarPorVencer());
        $this->assertFalse($this->servicio()->avisarPorVencer());
        Http::assertSentCount(1);
    }

    public function test_si_falla_la_base_al_buscar_el_inventario_se_lista_igual(): void
    {
        Http::fake();
        $this->producto('Leche', '2026-12-15');
        Log::shouldReceive('error')->once()->withArgs(fn ($m) => str_starts_with($m, '[vencimiento] Falló el aviso de productos por vencer'));
        DB::beforeExecuting(function (string $sql) {
            if (str_contains($sql, 'avisos_diarios')) {
                throw new RuntimeException('base ocupada');
            }
        });

        $this->comoAdmin()->getJson('/api/v1/productos')->assertOk()->assertJsonCount(1, 'productos');
        Http::assertNothingSent();
    }

    public function test_sin_tokens_de_administrador_no_marca_el_dia_y_al_registrar_uno_se_avisa(): void
    {
        $this->fakeExpo();
        PushToken::whereHas('usuario', fn ($q) => $q->where('rol', 'admin'))->delete();
        $this->producto('Leche', '2026-12-15');

        // La app lista productos antes de registrar el token del dispositivo.
        $this->comoAdmin()->getJson('/api/v1/productos')->assertOk();
        $this->assertFalse($this->servicio()->avisarPorVencer());
        $this->assertSame(0, DB::table('avisos_diarios')->count());
        Http::assertNothingSent();

        $this->comoAdmin()->postJson('/api/v1/push-tokens', ['token' => 'ExponentPushToken[nuevo]'])->assertCreated();

        $this->assertSame(['ExponentPushToken[nuevo]'], array_column($this->enviados(), 'to'));
        $this->assertSame('2026-12-13', DB::table('avisos_diarios')->value('dia'));
    }

    public function test_si_nadie_recibe_el_aviso_la_marca_se_deshace(): void
    {
        // Hay un token de administrador, pero no es de Expo: el aviso no se arma para nadie.
        $this->fakeExpo();
        PushToken::whereHas('usuario', fn ($q) => $q->where('rol', 'admin'))->update(['token' => 'no-es-de-expo']);
        $this->producto('Leche', '2026-12-15');

        $this->assertFalse($this->servicio()->avisarPorVencer());

        $this->assertSame('2026-12-12', DB::table('avisos_diarios')->value('dia'));
        Http::assertNothingSent();
    }

    public function test_un_cliente_que_registra_su_token_no_dispara_el_aviso_de_productos(): void
    {
        $this->fakeExpo();
        $this->producto('Leche', '2026-12-15');

        $this->comoCliente()->postJson('/api/v1/push-tokens', ['token' => 'ExponentPushToken[cliente-nuevo]'])->assertCreated();

        Http::assertNothingSent();
    }

    // --- programador ---

    public function test_el_comando_avisa_y_esta_programado_en_la_zona_de_la_tienda(): void
    {
        $this->fakeExpo();
        $this->producto('Leche', '2026-12-15');

        $this->artisan('productos:avisar-vencimiento')->expectsOutput('Aviso de productos por vencer enviado.')->assertSuccessful();
        $this->artisan('productos:avisar-vencimiento')->doesntExpectOutputToContain('enviado')->assertSuccessful();
        Http::assertSentCount(1);

        $evento = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains((string) $e->command, 'productos:avisar-vencimiento'));
        $this->assertNotNull($evento);
        $this->assertSame('0 * * * *', $evento->expression);
        $this->assertSame('America/Guayaquil', $evento->timezone);
        $this->assertTrue($evento->withoutOverlapping);
    }
}
