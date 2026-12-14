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

    public function test_si_expo_no_responde_las_reservas_se_listan_igual_y_no_se_reintenta(): void
    {
        Http::fake([self::EXPO => fn () => throw new ConnectionException('sin red')]);
        $reserva = $this->reserva('2026-12-13T19:00:00Z');

        $this->comoCliente($this->ana)->getJson('/api/v1/reservas')->assertOk()->assertJsonCount(1, 'reservas');

        $this->assertNotNull($reserva->fresh()->aviso_vencimiento_en);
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
