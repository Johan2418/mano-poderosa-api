<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\PushToken;
use App\Models\Reserva;
use App\Models\Usuario;
use App\Services\ReservasServicio;
use App\Support\ReglasReserva;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/** Aviso al cliente antes de que venza su reserva. */
class AvisoReservaPorVencerTest extends TestCase
{
    use RefreshDatabase;

    private const EXPO = 'https://exp.host/--/api/v2/push/send';

    private Cliente $ana;

    protected function setUp(): void
    {
        parent::setUp();
        config(['manodura.aviso_reserva_horas_antes' => 3, 'manodura.tienda_zona_horaria' => 'America/Guayaquil']);
        // 13 de diciembre, 12:00 en Guayaquil (UTC-5).
        $this->travelTo('2026-12-13T17:00:00Z');
        $this->ana = Cliente::factory()->create(['nombre' => 'Ana', 'usuario_id' => Usuario::factory()->create()->id]);
        PushToken::create(['usuario_id' => $this->ana->usuario_id, 'token' => 'ExponentPushToken[ana]']);
        PushToken::create(['usuario_id' => Usuario::factory()->admin()->create()->id, 'token' => 'ExponentPushToken[admin]']);
        $beto = Cliente::factory()->create(['usuario_id' => Usuario::factory()->create()->id]);
        PushToken::create(['usuario_id' => $beto->usuario_id, 'token' => 'ExponentPushToken[beto]']);
    }

    private function servicio(): ReservasServicio
    {
        return $this->app->make(ReservasServicio::class);
    }

    private function reserva(string $venceEn, string $estado = ReglasReserva::PENDIENTE): Reserva
    {
        return Reserva::factory()->create(['cliente_id' => $this->ana->id, 'estado' => $estado, 'vence_en' => $venceEn]);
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

    public function test_avisa_una_sola_vez_al_dueno_cuando_faltan_menos_de_las_horas_configuradas(): void
    {
        $this->fakeExpo();
        $reserva = $this->reserva('2026-12-13T19:30:00Z'); // 14:30 en la tienda, faltan 2 h 30 min

        $this->assertSame(1, $this->servicio()->avisarPorVencer());
        $this->assertSame(0, $this->servicio()->avisarPorVencer());

        $this->assertSame([[
            'to' => 'ExponentPushToken[ana]',
            'sound' => 'default',
            'channelId' => 'default',
            'title' => 'Tu pedido está por vencer',
            'body' => "Tu reserva #{$reserva->id} vence hoy a las 14:30. Retírala antes de esa hora o se liberarán los productos.",
            'data' => ['tipo' => 'reserva_por_vencer', 'reservaId' => $reserva->id],
        ]], $this->enviados());
        $this->assertEquals(now(), $reserva->fresh()->aviso_vencimiento_en);
    }

    public function test_sin_token_no_se_marca_y_al_registrar_uno_se_avisa(): void
    {
        $this->fakeExpo();
        PushToken::where('usuario_id', $this->ana->usuario_id)->delete();
        $reserva = $this->reserva('2026-12-13T19:30:00Z');

        $this->assertSame(0, $this->servicio()->avisarPorVencer());
        $this->comoCliente($this->ana)->getJson('/api/v1/reservas')->assertOk();
        $this->assertNull($reserva->fresh()->aviso_vencimiento_en);
        Http::assertNothingSent();

        $this->comoCliente($this->ana)->postJson('/api/v1/push-tokens', ['token' => 'ExponentPushToken[ana-nuevo]'])->assertCreated();

        $this->assertSame([['ExponentPushToken[ana-nuevo]', $reserva->id]], array_map(fn ($m) => [$m['to'], $m['data']['reservaId']], $this->enviados()));
        $this->assertNotNull($reserva->fresh()->aviso_vencimiento_en);
    }

    public function test_las_reservas_sin_token_no_ocupan_el_tope_del_camino_perezoso(): void
    {
        $this->fakeExpo();
        $sinToken = Cliente::factory()->create(['usuario_id' => Usuario::factory()->create()->id]);
        for ($i = 0; $i < 50; $i++) {
            Reserva::factory()->create(['cliente_id' => $sinToken->id, 'vence_en' => '2026-12-13T18:00:00Z']);
        }
        $deAna = $this->reserva('2026-12-13T19:30:00Z'); // vence después: quedaría fuera de las primeras 50

        $this->comoCliente($this->ana)->getJson('/api/v1/reservas')->assertOk();

        $this->assertSame([$deAna->id], array_column(array_column($this->enviados(), 'data'), 'reservaId'));
        $this->assertSame(0, Reserva::where('cliente_id', $sinToken->id)->whereNotNull('aviso_vencimiento_en')->count());
    }

    public function test_si_el_token_desaparece_antes_de_enviar_la_reserva_se_desmarca(): void
    {
        $this->fakeExpo();
        $reserva = $this->reserva('2026-12-13T19:30:00Z');
        DB::beforeExecuting(function (string $sql) {
            if (str_starts_with($sql, 'update reservas set aviso_vencimiento_en')) {
                PushToken::where('token', 'ExponentPushToken[ana]')->delete();
            }
        });

        $this->assertSame(0, $this->servicio()->avisarPorVencer());

        $this->assertNull($reserva->fresh()->aviso_vencimiento_en);
        Http::assertNothingSent();
    }

    public function test_marcar_el_aviso_no_cuenta_como_edicion(): void
    {
        $this->fakeExpo();
        $reserva = $this->reserva('2026-12-13T19:30:00Z');
        $antes = $reserva->fresh()->actualizada_en;
        $this->travel(5)->minutes();

        $this->servicio()->avisarPorVencer();

        $this->assertEquals($antes, $reserva->fresh()->actualizada_en);
    }

    public function test_con_tres_horas_o_mas_todavia_no_avisa(): void
    {
        $this->fakeExpo();
        $reserva = $this->reserva('2026-12-13T20:00:00Z'); // faltan exactamente 3 h

        $this->assertSame(0, $this->servicio()->avisarPorVencer());
        $this->travel(1)->second();
        $this->assertSame(1, $this->servicio()->avisarPorVencer());
        $this->assertSame($reserva->id, $this->enviados()[0]['data']['reservaId']);
    }

    public function test_cada_estado_activo_avisa_y_los_finales_no(): void
    {
        $this->fakeExpo();
        foreach (ReglasReserva::ESTADOS as $estado) {
            $this->reserva('2026-12-13T19:00:00Z', $estado);
        }

        $this->assertSame(3, $this->servicio()->avisarPorVencer());
        $avisadas = array_column(array_column($this->enviados(), 'data'), 'reservaId');
        $this->assertEqualsCanonicalizing(
            Reserva::whereIn('estado', ReglasReserva::ACTIVOS)->pluck('id')->all(),
            $avisadas,
        );
        $this->assertSame(0, Reserva::whereNotIn('estado', ReglasReserva::ACTIVOS)->whereNotNull('aviso_vencimiento_en')->count());
    }

    public function test_una_reserva_entregada_o_cancelada_despues_ya_no_avisa(): void
    {
        $this->fakeExpo();
        $entregada = $this->reserva('2026-12-13T19:00:00Z', ReglasReserva::LISTA);
        $cancelada = $this->reserva('2026-12-13T19:00:00Z');
        $entregada->update(['estado' => ReglasReserva::ENTREGADA]);
        $cancelada->update(['estado' => ReglasReserva::CANCELADA]);

        $this->assertSame(0, $this->servicio()->avisarPorVencer());
        Http::assertNothingSent();
    }

    public function test_una_reserva_ya_vencida_se_vence_y_no_avisa(): void
    {
        $this->fakeExpo();
        $reserva = $this->reserva('2026-12-13T16:59:00Z');

        $this->comoCliente($this->ana)->getJson('/api/v1/reservas')->assertOk()->assertJsonPath('reservas.0.estado', 'Vencida');

        Http::assertNothingSent();
        $this->assertNull($reserva->fresh()->aviso_vencimiento_en);
    }

    public function test_cerca_de_medianoche_indica_el_dia(): void
    {
        $this->fakeExpo();
        $this->travelTo('2026-12-14T03:00:00Z'); // 22:00 del 13 en la tienda
        $reserva = $this->reserva('2026-12-14T05:30:00Z'); // 00:30 del 14 en la tienda

        $this->servicio()->avisarPorVencer();

        $this->assertSame(
            "Tu reserva #{$reserva->id} vence el 14/12 a las 00:30. Retírala antes de esa hora o se liberarán los productos.",
            $this->enviados()[0]['body'],
        );
    }

    public function test_con_cero_horas_no_avisa(): void
    {
        $this->fakeExpo();
        config(['manodura.aviso_reserva_horas_antes' => 0]);
        $this->reserva('2026-12-13T17:01:00Z');

        $this->assertSame(0, $this->servicio()->avisarPorVencer());
        Http::assertNothingSent();
    }

    // --- forma perezosa y programador ---

    public function test_consultar_las_reservas_dispara_el_aviso_una_vez(): void
    {
        $this->fakeExpo();
        $reserva = $this->reserva('2026-12-13T19:00:00Z');

        $this->comoCliente($this->ana)->getJson('/api/v1/reservas')->assertOk();
        $this->comoAdmin()->getJson("/api/v1/reservas/{$reserva->id}")->assertOk();

        Http::assertSentCount(1);
        $this->assertSame(['ExponentPushToken[ana]'], array_column($this->enviados(), 'to'));
    }

    /** Expo con un comportamiento que la prueba puede cambiar; guarda las opciones de cada envío. */
    private function expoControlado(string &$modo, array &$opciones): void
    {
        Http::fake([self::EXPO => function (Request $p, array $o) use (&$modo, &$opciones) {
            $opciones[] = $o;

            return match ($modo) {
                'sin_red' => throw new ConnectionException('sin red'),
                'error' => Http::response(['errors' => [['code' => 'INTERNAL']]], 500),
                'incierto' => Http::response('no es json'),
                default => Http::response(['data' => array_fill(0, count($p->data()), ['status' => 'ok'])]),
            };
        }]);
    }

    public function test_si_expo_no_recibio_nada_las_reservas_se_listan_igual_y_se_reintenta(): void
    {
        [$modo, $opciones] = ['sin_red', []];
        $this->expoControlado($modo, $opciones);
        $reserva = $this->reserva('2026-12-13T19:00:00Z');

        $this->comoCliente($this->ana)->getJson('/api/v1/reservas')->assertOk()->assertJsonCount(1, 'reservas');
        $this->assertNull($reserva->fresh()->aviso_vencimiento_en, 'Sin conexión no queda marcada sin aviso.');

        $modo = 'ok';
        $this->assertSame(1, $this->servicio()->avisarPorVencer());
        $this->assertNotNull($reserva->fresh()->aviso_vencimiento_en);
        $this->assertSame(0, $this->servicio()->avisarPorVencer());
        $this->assertCount(2, $opciones);
    }

    public function test_si_expo_rechaza_el_lote_entero_se_desmarca(): void
    {
        [$modo, $opciones] = ['error', []];
        $this->expoControlado($modo, $opciones);
        $reserva = $this->reserva('2026-12-13T19:00:00Z');

        $this->assertSame(0, $this->servicio()->avisarPorVencer());

        $this->assertNull($reserva->fresh()->aviso_vencimiento_en);
    }

    public function test_si_no_se_sabe_si_expo_lo_recibio_queda_marcada_para_no_duplicarlo(): void
    {
        [$modo, $opciones] = ['incierto', []];
        $this->expoControlado($modo, $opciones);
        $reserva = $this->reserva('2026-12-13T19:00:00Z');

        $this->assertSame(1, $this->servicio()->avisarPorVencer());
        $this->assertSame(0, $this->servicio()->avisarPorVencer());

        $this->assertNotNull($reserva->fresh()->aviso_vencimiento_en);
        $this->assertCount(1, $opciones);
    }

    public function test_todos_los_avisos_de_una_pasada_van_en_un_solo_envio(): void
    {
        $this->fakeExpo();
        $beto = Cliente::where('id', '!=', $this->ana->id)->first();
        $primera = $this->reserva('2026-12-13T18:00:00Z');
        $segunda = $this->reserva('2026-12-13T19:00:00Z');
        $deBeto = Reserva::factory()->create(['cliente_id' => $beto->id, 'vence_en' => '2026-12-13T19:30:00Z']);

        $this->assertSame(3, $this->servicio()->avisarPorVencer());

        Http::assertSentCount(1);
        $this->assertSame(
            [['ExponentPushToken[ana]', $primera->id], ['ExponentPushToken[ana]', $segunda->id], ['ExponentPushToken[beto]', $deBeto->id]],
            array_map(fn ($m) => [$m['to'], $m['data']['reservaId']], $this->enviados()),
        );
    }

    public function test_el_camino_perezoso_usa_tiempos_cortos_y_a_lo_sumo_50_reservas_por_pasada(): void
    {
        [$modo, $opciones] = ['ok', []];
        $this->expoControlado($modo, $opciones);
        for ($i = 0; $i < 51; $i++) {
            $this->reserva('2026-12-13T19:00:00Z');
        }

        $this->comoCliente($this->ana)->getJson('/api/v1/reservas')->assertOk();
        $this->assertSame(1, Reserva::whereNull('aviso_vencimiento_en')->count());
        $this->comoCliente($this->ana)->getJson('/api/v1/reservas')->assertOk();
        $this->assertSame(0, Reserva::whereNull('aviso_vencimiento_en')->count());

        $this->assertSame([50, 1], array_map(fn ($p) => count($p[0]->data()), Http::recorded()->all()));
        $this->assertSame([2, 4], [$opciones[0]['connect_timeout'], $opciones[0]['timeout']]);
    }

    public function test_el_programador_usa_los_tiempos_normales_y_no_tiene_tope(): void
    {
        [$modo, $opciones] = ['ok', []];
        $this->expoControlado($modo, $opciones);
        for ($i = 0; $i < 51; $i++) {
            $this->reserva('2026-12-13T19:00:00Z');
        }

        $this->artisan('reservas:vencer')->expectsOutput('51 aviso(s) de reserva por vencer.')->assertSuccessful();

        $this->assertSame([3, 5], [$opciones[0]['connect_timeout'], $opciones[0]['timeout']]);
    }

    public function test_si_falla_la_base_al_avisar_las_reservas_se_listan_igual(): void
    {
        Http::fake();
        $this->reserva('2026-12-13T19:00:00Z');
        Log::shouldReceive('error')->once()->withArgs(fn ($m) => str_starts_with($m, '[vencimiento] Falló el aviso de reservas por vencer'));
        DB::beforeExecuting(function (string $sql) {
            if (str_contains($sql, '"aviso_vencimiento_en" is null')) {
                throw new RuntimeException('base ocupada');
            }
        });

        $this->comoCliente($this->ana)->getJson('/api/v1/reservas')->assertOk()->assertJsonCount(1, 'reservas');
        Http::assertNothingSent();
    }

    public function test_el_comando_de_vencimiento_tambien_avisa(): void
    {
        $this->fakeExpo();
        $this->reserva('2026-12-13T19:00:00Z');
        $this->reserva('2026-12-13T16:00:00Z');

        $this->artisan('reservas:vencer')
            ->expectsOutput('1 reserva(s) vencida(s).')
            ->expectsOutput('1 aviso(s) de reserva por vencer.')
            ->assertSuccessful();
        $this->artisan('reservas:vencer')->doesntExpectOutputToContain('aviso')->assertSuccessful();
        Http::assertSentCount(1);
    }
}
