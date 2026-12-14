<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\PushToken;
use App\Models\Usuario;
use App\Services\AvisosServicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PushTest extends TestCase
{
    use RefreshDatabase;

    private const RUTA = '/api/v1/push-tokens';

    private const EXPO = 'https://exp.host/--/api/v2/push/send';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests(); // también lo hace TestCase; aquí queda explícito
        config(['manodura.expo_access_token' => null]);
    }

    private function avisos(): AvisosServicio
    {
        return $this->app->make(AvisosServicio::class);
    }

    private function token(Usuario $usuario, string $token): PushToken
    {
        return PushToken::create(['usuario_id' => $usuario->id, 'token' => $token]);
    }

    /** Respuesta de Expo con un ticket por mensaje enviado. */
    private function tickets(array $respuestas = []): \Closure
    {
        return function (Request $peticion) use ($respuestas) {
            $tickets = collect($peticion->data())->map(
                fn ($mensaje) => $respuestas[$mensaje['to']] ?? ['status' => 'ok', 'id' => 'abc'],
            )->all();

            return Http::response(['data' => $tickets]);
        };
    }

    // --- registro y baja ---

    public function test_registrar_es_idempotente_y_reasigna(): void
    {
        $ana = Usuario::factory()->create();
        $beto = Usuario::factory()->create();
        $token = 'ExponentPushToken[compartido]';

        $this->actingAs($ana, 'sanctum')->postJson(self::RUTA, ['token' => $token, 'plataforma' => 'android'])
            ->assertCreated()
            ->assertJsonPath('pushToken.token', $token)
            ->assertJsonPath('pushToken.plataforma', 'android');
        $this->actingAs($ana, 'sanctum')->postJson(self::RUTA, ['token' => $token])->assertCreated();
        $this->assertSame(1, PushToken::count());

        $respuesta = $this->actingAs($beto, 'sanctum')->postJson(self::RUTA, ['token' => $token, 'plataforma' => 'ios'])->assertCreated();

        $this->assertSame(1, PushToken::count());
        $this->assertSame($beto->id, PushToken::first()->usuario_id);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $respuesta->json('pushToken.actualizadoEn'));
    }

    public function test_registrar_valida_el_cuerpo(): void
    {
        $usuario = Usuario::factory()->create();

        foreach ([[], ['token' => 'corto'], ['token' => str_repeat('a', 301)], ['token' => ['x']],
            ['token' => 'ExponentPushToken[ok]', 'plataforma' => 'windows'], ['token' => 'ExponentPushToken[ok]', 'plataforma' => ['ios']]] as $cuerpo) {
            $this->actingAs($usuario, 'sanctum')->postJson(self::RUTA, $cuerpo)
                ->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
        }
        $this->assertSame(0, PushToken::count());
    }

    public static function tokensSinFormatoDeExpo(): array
    {
        return [
            'texto cualquiera' => ['abcdefghijklmnop'],
            'de FCM' => ['fcm:abcdefghijklmnop'],
            'sin contenido' => ['ExponentPushToken[]'],
            'sin cerrar' => ['ExponentPushToken[abc'],
            'con algo después' => ['ExponentPushToken[abc]x'],
            'otro prefijo' => ['ExpoToken[abcdefgh]'],
        ];
    }

    #[DataProvider('tokensSinFormatoDeExpo')]
    public function test_registrar_exige_el_formato_de_expo(string $token): void
    {
        $this->actingAs(Usuario::factory()->create(), 'sanctum')->postJson(self::RUTA, ['token' => $token])
            ->assertStatus(400)
            ->assertJsonPath('error.detalles', [['campo' => 'token', 'mensaje' => 'El token no tiene el formato de Expo (ExponentPushToken[...]).']]);
        $this->assertSame(0, PushToken::count());
    }

    public function test_registrar_acepta_los_dos_prefijos_de_expo(): void
    {
        $usuario = Usuario::factory()->create();
        foreach (['ExponentPushToken[xxxxxxxxxxxxxxxxxxxxxx]', 'ExpoPushToken[yyyyyyyyyyyyyyyyyyyyyy]'] as $token) {
            $this->actingAs($usuario, 'sanctum')->postJson(self::RUTA, ['token' => $token])->assertCreated();
        }
        $this->assertSame(2, PushToken::count());
    }

    public function test_un_token_viejo_sin_formato_se_puede_quitar(): void
    {
        // Pudo guardarse antes de exigir el formato: la baja no lo valida para no dejarlo atascado.
        $usuario = Usuario::factory()->create();
        $this->token($usuario, 'token-viejo-sin-formato');

        $this->actingAs($usuario, 'sanctum')->deleteJson(self::RUTA, ['token' => 'token-viejo-sin-formato'])->assertNoContent();
    }

    public function test_registrar_exige_sesion(): void
    {
        $this->postJson(self::RUTA, ['token' => 'ExponentPushToken[ana]'])->assertUnauthorized();
    }

    public function test_solo_el_dueno_quita_su_token(): void
    {
        $ana = Usuario::factory()->create();
        $beto = Usuario::factory()->create();
        $this->token($ana, 'ExponentPushToken[ana]');

        $this->actingAs($beto, 'sanctum')->deleteJson(self::RUTA, ['token' => 'ExponentPushToken[ana]'])
            ->assertNotFound()->assertJsonPath('error.codigo', 'NO_ENCONTRADO');
        $this->assertSame(1, PushToken::count());

        $this->actingAs($ana, 'sanctum')->deleteJson(self::RUTA, ['token' => 'ExponentPushToken[ana]'])->assertNoContent();
        $this->assertSame(0, PushToken::count());
    }

    // --- envío ---

    public function test_envia_a_expo_con_datos(): void
    {
        Http::fake([self::EXPO => $this->tickets()]);
        $admin = Usuario::factory()->admin()->create();
        $this->token($admin, 'ExponentPushToken[admin]');
        $this->token(Usuario::factory()->create(), 'ExponentPushToken[cliente]');

        $this->avisos()->avisarAdmins('Nuevo pedido', 'Ana hizo un pedido', ['tipo' => 'reserva', 'id' => 7]);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $p) => $p->url() === self::EXPO
            && $p->method() === 'POST'
            && json_decode($p->body(), true) === [[
                'to' => 'ExponentPushToken[admin]',
                'sound' => 'default', 'channelId' => 'default',
                'title' => 'Nuevo pedido',
                'body' => 'Ana hizo un pedido',
                'data' => ['tipo' => 'reserva', 'id' => 7],
            ]]
            && $p->header('Authorization') === []);
    }

    public function test_avisar_cliente_solo_envia_a_sus_tokens(): void
    {
        Http::fake([self::EXPO => $this->tickets()]);
        $cliente = Cliente::factory()->create();
        $usuario = Usuario::factory()->create();
        $cliente->update(['usuario_id' => $usuario->id]);
        $this->token($usuario, 'ExponentPushToken[mio]');
        $this->token(Usuario::factory()->create(), 'ExponentPushToken[ajeno]');

        $this->avisos()->avisarCliente($cliente->id, 'Tu pago fue aprobado', 'Gracias', []);

        Http::assertSent(fn (Request $p) => array_column($p->data(), 'to') === ['ExponentPushToken[mio]']);
    }

    public function test_los_datos_vacios_viajan_como_objeto(): void
    {
        Http::fake([self::EXPO => $this->tickets()]);
        $this->token(Usuario::factory()->admin()->create(), 'ExponentPushToken[admin]');

        $this->avisos()->avisarAdmins('T', 'C', []);

        Http::assertSent(fn (Request $p) => str_contains($p->body(), '"data":{}'));
    }

    public function test_envia_el_token_de_acceso_solo_si_existe(): void
    {
        config(['manodura.expo_access_token' => 'secreto']);
        Http::fake([self::EXPO => $this->tickets()]);
        $this->token(Usuario::factory()->admin()->create(), 'ExponentPushToken[admin]');

        $this->avisos()->avisarAdmins('T', 'C', []);

        Http::assertSent(fn (Request $p) => $p->header('Authorization') === ['Bearer secreto']);
    }

    public function test_ignora_tokens_que_no_son_de_expo(): void
    {
        Http::fake([self::EXPO => $this->tickets()]);
        $admin = Usuario::factory()->admin()->create();
        foreach (['ExpoPushToken[nuevo]', 'ExponentPushToken[viejo]', 'cualquier-cosa-larga', 'ExponentPushToken[sin-cierre', "ExponentPushToken[nl]\n", 'FooPushToken[x]'] as $t) {
            $this->token($admin, $t);
        }

        $this->avisos()->avisarAdmins('T', 'C', []);

        Http::assertSent(function (Request $p) {
            $para = array_column($p->data(), 'to');
            sort($para);

            return $para === ['ExpoPushToken[nuevo]', 'ExponentPushToken[viejo]'];
        });
    }

    public function test_sin_tokens_no_llama_a_expo(): void
    {
        Http::fake();
        // Sin destinatarios el aviso no llegó a nadie: quien llama puede reintentarlo sin duplicarlo.
        $this->assertFalse($this->avisos()->avisarAdmins('T', 'C', []));
        $this->assertFalse($this->avisos()->avisarCliente(Cliente::factory()->create()->id, 'T', 'C', []));
        $this->token(Usuario::factory()->admin()->create(), 'no-es-de-expo');
        $this->assertFalse($this->avisos()->avisarAdmins('T', 'C', []), 'Un token inválido tampoco cuenta.');

        Http::assertNothingSent();
    }

    public function test_envia_en_lotes_de_100(): void
    {
        Http::fake([self::EXPO => $this->tickets()]);
        $admin = Usuario::factory()->admin()->create();
        DB::table('push_tokens')->insert(array_map(
            fn ($i) => ['usuario_id' => $admin->id, 'token' => "ExponentPushToken[t$i]"],
            range(1, 250),
        ));

        $this->avisos()->avisarAdmins('T', 'C', []);

        $tamanos = [];
        Http::assertSentCount(3);
        Http::assertSent(function (Request $p) use (&$tamanos) {
            $tamanos[] = count($p->data());

            return true;
        });
        sort($tamanos);
        $this->assertSame([50, 100, 100], $tamanos);
    }

    // --- fallos ---

    public function test_expo_caido_no_lanza(): void
    {
        $intentos = 0;
        Http::fake([self::EXPO => function () use (&$intentos) {
            $intentos++;
            throw new ConnectionException('sin red');
        }]);
        $this->token(Usuario::factory()->admin()->create(), 'ExponentPushToken[admin]');

        $this->avisos()->avisarAdmins('T', 'C', []);

        $this->assertSame(1, $intentos);
        $this->assertSame(1, PushToken::count());
    }

    public function test_un_fallo_de_conexion_corta_los_lotes_restantes(): void
    {
        $intentos = 0;
        Http::fake([self::EXPO => function () use (&$intentos) {
            $intentos++;
            throw new ConnectionException('sin red');
        }]);
        $admin = Usuario::factory()->admin()->create();
        DB::table('push_tokens')->insert(array_map(
            fn ($i) => ['usuario_id' => $admin->id, 'token' => "ExponentPushToken[t$i]"],
            range(1, 250),
        ));

        $this->avisos()->avisarAdmins('T', 'C', []);

        $this->assertSame(1, $intentos);
    }

    public function test_avisar_clientes_informa_solo_los_avisos_que_seguro_no_llegaron(): void
    {
        $intentos = 0;
        Http::fake([self::EXPO => function (Request $p) use (&$intentos) {
            // El primer lote llega; el segundo no consigue conectar.
            return ++$intentos === 1
                ? Http::response(['data' => array_fill(0, count($p->data()), ['status' => 'ok'])])
                : throw new ConnectionException('sin red');
        }]);
        $clientes = [];
        foreach ([99, 2, 1] as $i => $dispositivos) {
            $cliente = Cliente::factory()->create(['usuario_id' => Usuario::factory()->create()->id]);
            DB::table('push_tokens')->insert(array_map(
                fn ($n) => ['usuario_id' => $cliente->usuario_id, 'token' => "ExponentPushToken[c{$i}-{$n}]"],
                range(1, $dispositivos),
            ));
            $clientes[] = $cliente;
        }
        $sinDispositivos = Cliente::factory()->create();
        $aviso = fn (Cliente $c) => ['clienteId' => $c->id, 'titulo' => 'T', 'cuerpo' => 'C', 'datos' => []];

        $noLlegaron = $this->avisos()->avisarClientes([
            'a' => $aviso($clientes[0]), 'b' => $aviso($clientes[1]), 'c' => $aviso($clientes[2]), 'd' => $aviso($sinDispositivos),
        ]);

        // "b" tiene un mensaje en cada lote: uno llegó, así que no se reintenta (se duplicaría).
        // "d" no tiene dispositivos: no llegó a nadie.
        $this->assertSame(['c', 'd'], $noLlegaron);
        $this->assertSame(2, $intentos);
    }

    public function test_si_falla_antes_de_enviar_informa_todos_los_avisos(): void
    {
        Http::fake();
        DB::beforeExecuting(fn () => throw new \RuntimeException('base caída'));

        $this->assertSame([7, 9], $this->avisos()->avisarClientes([
            7 => ['clienteId' => 1, 'titulo' => 'T', 'cuerpo' => 'C', 'datos' => []],
            9 => ['clienteId' => 2, 'titulo' => 'T', 'cuerpo' => 'C', 'datos' => []],
        ]));
        $this->assertFalse($this->avisos()->avisarAdmins('T', 'C', []));
        Http::assertNothingSent();
    }

    public function test_un_lote_con_error_http_no_detiene_el_siguiente(): void
    {
        Http::fake([self::EXPO => Http::sequence()->push('caído', 500)->push(['data' => []])]);
        $admin = Usuario::factory()->admin()->create();
        DB::table('push_tokens')->insert(array_map(
            fn ($i) => ['usuario_id' => $admin->id, 'token' => "ExponentPushToken[t$i]"],
            range(1, 150),
        ));

        $this->avisos()->avisarAdmins('T', 'C', []);

        Http::assertSentCount(2);
    }

    public static function respuestasMalFormadas(): array
    {
        return [
            'no es JSON' => ['no es json'],
            'data es texto' => [['data' => 'x']],
            'errors de nivel superior' => [['errors' => [['code' => 'PUSH_TOO_MANY_EXPERIENCE_IDS']]]],
            'menos tickets que mensajes' => [['data' => []]],
            'más tickets que mensajes' => [['data' => [['status' => 'ok'], ['status' => 'ok']]]],
            'ticket nulo' => [['data' => [null]]],
            'ticket escalar' => [['data' => [5]]],
        ];
    }

    #[DataProvider('respuestasMalFormadas')]
    public function test_respuestas_mal_formadas_no_lanzan_ni_borran_tokens(mixed $cuerpo): void
    {
        Http::fake([self::EXPO => Http::response($cuerpo)]);
        Log::spy();
        $this->token(Usuario::factory()->admin()->create(), 'ExponentPushToken[admin]');

        $this->avisos()->avisarAdmins('T', 'C', []);

        Http::assertSentCount(1);
        $this->assertSame(1, PushToken::count());
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_un_error_de_base_de_datos_no_lanza(): void
    {
        Http::fake();
        Log::spy();
        DB::beforeExecuting(fn () => throw new \PDOException('base caída'));

        $this->avisos()->avisarAdmins('T', 'C', []);
        $this->avisos()->avisarCliente(1, 'T', 'C', []);

        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_borra_token_no_registrado(): void
    {
        Http::fake([self::EXPO => $this->tickets([
            'ExponentPushToken[muerto]' => ['status' => 'error', 'message' => 'no registrado', 'details' => ['error' => 'DeviceNotRegistered']],
            'ExponentPushToken[otro]' => ['status' => 'error', 'message' => 'mensaje largo', 'details' => ['error' => 'MessageTooBig']],
        ])]);
        $admin = Usuario::factory()->admin()->create();
        foreach (['muerto', 'otro', 'vivo'] as $t) {
            $this->token($admin, "ExponentPushToken[$t]");
        }

        $this->avisos()->avisarAdmins('T', 'C', []);

        $this->assertEqualsCanonicalizing(
            ['ExponentPushToken[otro]', 'ExponentPushToken[vivo]'],
            PushToken::pluck('token')->all(),
        );
    }

    public function test_el_registro_no_incluye_el_token_completo(): void
    {
        $completo = 'ExponentPushToken[abcdefghijklmnopqrstuvwxyz0123456789]';
        Http::fake([self::EXPO => $this->tickets([
            $completo => ['status' => 'error', 'message' => "\"$completo\" is not a registered push notification recipient", 'details' => ['error' => 'DeviceNotRegistered']],
        ])]);
        $textos = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($mensaje, $contexto = []) use (&$textos) {
            $textos[] = $mensaje.json_encode($contexto);
        });
        $this->token(Usuario::factory()->admin()->create(), $completo);

        $this->avisos()->avisarAdmins('T', 'C', []);

        $this->assertNotEmpty($textos);
        foreach ($textos as $texto) {
            $this->assertStringNotContainsString($completo, $texto);
            $this->assertStringNotContainsString('0123456789', $texto);
        }
    }

    public function test_las_peticiones_reales_estan_bloqueadas_en_las_pruebas(): void
    {
        $this->expectException(\RuntimeException::class);
        Http::get('https://exp.host/--/api/v2/push/send');
    }
}
