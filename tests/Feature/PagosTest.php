<?php

namespace Tests\Feature;

use App\Models\Archivo;
use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\Pago;
use App\Models\PushToken;
use App\Models\Usuario;
use App\Services\CuentasServicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\SubeArchivos;
use Tests\TestCase;

class PagosTest extends TestCase
{
    use RefreshDatabase, SubeArchivos;

    private const RUTA = '/api/v1/pagos';

    private Cliente $ana;

    private Cliente $beto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = Cliente::factory()->create(['nombre' => 'Ana', 'usuario_id' => Usuario::factory()->create()->id]);
        $this->beto = Cliente::factory()->create(['nombre' => 'Beto', 'usuario_id' => Usuario::factory()->create()->id]);
        $this->cuentas()->anotar($this->ana->id, 'cargo', 20, 'manual', null, 'Deuda', null);
    }

    private function cuentas(): CuentasServicio
    {
        return $this->app->make(CuentasServicio::class);
    }

    private function deuda(?Cliente $cliente = null): float
    {
        return $this->cuentas()->deuda(($cliente ?? $this->ana)->id);
    }

    private function pdf(): UploadedFile
    {
        return $this->subido('%PDF-1.4 comprobante', 'comp.pdf', 'application/pdf');
    }

    /** Sube un comprobante como el cliente indicado (Ana por defecto). */
    private function subir(string|int|float|array|null $monto, ?UploadedFile $archivo = null, array $campos = [], ?Cliente $como = null): TestResponse
    {
        $archivos = ['archivo' => $archivo ?? $this->subido(self::PNG.'x', 'comp.png')];

        return $this->comoCliente($como ?? $this->ana)
            ->enviarMultipart(self::RUTA, $archivos, ['monto' => $monto] + $campos);
    }

    /** Pago por aprobar de Ana, creado por la API. */
    private function pagoDeAna(float|string $monto = 8): int
    {
        return $this->subir((string) $monto)->assertCreated()->json('pago.id');
    }

    private function admin(): static
    {
        return $this->comoAdmin();
    }

    private function error(TestResponse $respuesta, int $estado, string $codigo): TestResponse
    {
        return $respuesta->assertStatus($estado)->assertJsonPath('error.codigo', $codigo);
    }

    private function tokenPush(Usuario $usuario, string $token): void
    {
        PushToken::create(['usuario_id' => $usuario->id, 'token' => $token]);
    }

    private function fakeExpo(): void
    {
        Http::fake(['*' => Http::response(['data' => [['status' => 'ok']]])]);
    }

    /** Verifica el único mensaje enviado a Expo. */
    private function assertPush(string $to, string $titulo, string $cuerpo, array $datos): void
    {
        Http::assertSentCount(1);
        Http::assertSent(function (Request $peticion) use ($to, $titulo, $cuerpo, $datos) {
            $this->assertSame([[
                'to' => $to, 'sound' => 'default', 'channelId' => 'default', 'title' => $titulo, 'body' => $cuerpo, 'data' => $datos,
            ]], json_decode($peticion->body(), true));

            return true;
        });
    }

    // --- subir ---

    public function test_subir_comprobante_crea_un_pago_por_aprobar_y_no_cambia_la_deuda(): void
    {
        $r = $this->subir('8')->assertCreated();

        $pago = $r->json('pago');
        $this->assertSame([
            'id', 'clienteId', 'cliente', 'monto', 'estado', 'nota', 'motivoRechazo', 'archivoId', 'archivoUrl',
            'revisadoPor', 'revisadoEn', 'creadoEn',
        ], array_keys($pago));
        $this->assertSame('por_aprobar', $pago['estado']);
        $this->assertEquals(8, $pago['monto']);
        $this->assertSame($this->ana->id, $pago['clienteId']);
        $this->assertSame(['id' => $this->ana->id, 'nombre' => 'Ana', 'telefono' => $this->ana->telefono], $pago['cliente']);
        $this->assertNull($pago['nota']);
        $this->assertNull($pago['motivoRechazo']);
        $this->assertNull($pago['revisadoPor']);
        $this->assertNull($pago['revisadoEn']);
        $this->assertSame("/api/v1/archivos/{$pago['archivoId']}", $pago['archivoUrl']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $pago['creadoEn']);
        $this->assertSame(20.0, $this->deuda());
        $this->assertSame(1, Movimiento::count());
    }

    public function test_el_comprobante_queda_privado_y_del_usuario_que_lo_sube(): void
    {
        $pago = $this->subir('8')->assertCreated()->json('pago');

        $archivo = Archivo::findOrFail($pago['archivoId']);
        $this->assertFalse($archivo->publico);
        $this->assertSame($this->ana->usuario_id, $archivo->propietario_id);
    }

    public function test_sin_archivo_devuelve_400_aunque_el_monto_sea_valido(): void
    {
        $r = $this->comoCliente($this->ana)->enviarMultipart(self::RUTA, [], ['monto' => '5']);

        $this->error($r, 400, 'ARCHIVO_REQUERIDO')->assertJsonPath('error.mensaje', 'Falta el archivo (campo "archivo").');
        $this->assertSame(0, Pago::count());
    }

    public function test_tipo_de_archivo_no_permitido_o_firma_falsa(): void
    {
        $this->error($this->subir('5', $this->subido('texto', 'a.txt', 'text/plain')), 400, 'TIPO_ARCHIVO_NO_PERMITIDO');
        $this->error($this->subir('5', $this->subido('no es png', 'a.png', 'image/png')), 400, 'TIPO_ARCHIVO_NO_PERMITIDO');
        $this->assertSame(0, Pago::count());
        $this->assertSame(0, Archivo::count());
    }

    public function test_el_administrador_no_sube_comprobantes(): void
    {
        $this->error($this->admin()->enviarMultipart(self::RUTA, ['archivo' => $this->pdf()], ['monto' => '5']), 403, 'PROHIBIDO');
        $this->assertSame(0, Archivo::count());
    }

    public function test_exige_autenticacion(): void
    {
        $this->post(self::RUTA, ['monto' => '5'], ['Accept' => 'application/json'])->assertUnauthorized();
    }

    // --- monto ---

    /** @return array<string, array{mixed, string}> */
    public static function montosValidos(): array
    {
        return [
            'entero' => ['5', '5.00'],
            'decimales' => ['5.50', '5.50'],
            'redondea hacia arriba' => ['5.555', '5.56'],
            'redondea hacia abajo' => ['5.554', '5.55'],
            'menor que un centavo redondea a uno' => ['0.005', '0.01'],
            'notación científica' => ['1e2', '100.00'],
            'máximo' => ['9999999999', '9999999999.00'],
            'máximo con decimales que redondean a cero' => ['9999999999.000', '9999999999.00'],
            'sin parte entera' => ['.5', '0.50'],
        ];
    }

    #[DataProvider('montosValidos')]
    public function test_monto_valido_como_texto_multipart(string $enviado, string $guardado): void
    {
        $r = $this->subir($enviado)->assertCreated();

        $this->assertSame($guardado, DB::table('pagos')->where('id', $r->json('pago.id'))->value('monto'));
        $this->assertEquals((float) $guardado, $r->json('pago.monto'));
    }

    /** @return array<string, array{mixed}> */
    public static function montosInvalidos(): array
    {
        return [
            'letras' => ['abc'],
            'vacío' => [''],
            'cero' => ['0'],
            'negativo' => ['-1'],
            'redondea a cero' => ['0.004'],
            'negativo que redondea a cero' => ['-0.001'],
            'sobre el máximo' => ['10000000000'],
            'apenas sobre el máximo' => ['9999999999.01'],
            'infinito' => ['1e999'],
            'hexadecimal' => ['0x10'],
            'coma decimal' => ['5,50'],
            'arreglo' => [['5']],
            'arreglo asociativo' => [['a' => '5']],
            'con texto' => ['5 pesos'],
        ];
    }

    #[DataProvider('montosInvalidos')]
    public function test_monto_invalido_devuelve_400_y_no_guarda_nada(mixed $enviado): void
    {
        $r = $this->subir($enviado)->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');

        $this->assertSame('monto', $r->json('error.detalles.0.campo'));
        $this->assertSame(0, Pago::count());
        $this->assertSame(0, Archivo::count());
    }

    public function test_falta_el_monto(): void
    {
        $r = $this->comoCliente($this->ana)->enviarMultipart(self::RUTA, ['archivo' => $this->pdf()], []);

        $this->error($r, 400, 'VALIDACION')->assertJsonPath('error.detalles.0.campo', 'monto');
    }

    // --- nota ---

    public function test_la_nota_se_recorta_y_acepta_300_caracteres(): void
    {
        $r = $this->subir('5', null, ['nota' => '  Transferencia del banco  '])->assertCreated();
        $this->assertSame('Transferencia del banco', $r->json('pago.nota'));

        $this->subir('5', null, ['nota' => str_repeat('ñ', 300)])->assertCreated();
        $this->assertSame(str_repeat('ñ', 300), Pago::orderByDesc('id')->value('nota'));
    }

    public function test_nota_demasiado_larga_o_con_otro_tipo(): void
    {
        $this->error($this->subir('5', null, ['nota' => str_repeat('a', 301)]), 400, 'VALIDACION')
            ->assertJsonPath('error.detalles.0.campo', 'nota');
        $this->error($this->subir('5', null, ['nota' => ['x']]), 400, 'VALIDACION')
            ->assertJsonPath('error.detalles.0.campo', 'nota');
        $this->assertSame(0, Pago::count());
    }

    public function test_nota_vacia_queda_sin_nota(): void
    {
        $this->assertNull($this->subir('5', null, ['nota' => '   '])->assertCreated()->json('pago.nota'));
    }

    // --- orden de errores (como Node: rol, forma del multipart, cuerpo, archivo) ---

    public function test_el_rol_se_comprueba_antes_que_el_cuerpo(): void
    {
        $this->error($this->admin()->enviarMultipart(self::RUTA, [], ['monto' => 'abc']), 403, 'PROHIBIDO');
    }

    public function test_el_cuerpo_se_valida_antes_que_el_archivo(): void
    {
        // Sin archivo y con monto inválido: manda la validación del cuerpo.
        $r = $this->comoCliente($this->ana)->enviarMultipart(self::RUTA, [], ['monto' => 'abc']);
        $this->error($r, 400, 'VALIDACION');

        // Archivo de tipo no permitido y monto inválido: también.
        $this->error($this->subir('abc', $this->subido('texto', 'a.txt', 'text/plain')), 400, 'VALIDACION');
    }

    public function test_los_errores_del_multipart_van_antes_que_la_validacion_del_cuerpo(): void
    {
        $grande = $this->subido('%PDF-'.str_repeat('a', 5 * 1024 * 1024), 'a.pdf', 'application/pdf');
        $this->error($this->subir('abc', $grande), 413, 'ARCHIVO_DEMASIADO_GRANDE');

        $this->error($this->subir('abc', $this->subido('', 'a.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE)), 413, 'ARCHIVO_DEMASIADO_GRANDE');
        $this->error($this->subir('abc', $this->subido('%PDF-', 'a.pdf', 'application/pdf', UPLOAD_ERR_PARTIAL)), 400, 'ARCHIVO_INVALIDO');

        $r = $this->comoCliente($this->ana)->enviarMultipart(self::RUTA, ['otro' => $this->pdf()], ['monto' => 'abc']);
        $this->error($r, 400, 'ARCHIVO_INVALIDO');
        $this->assertSame(0, Archivo::count());
    }

    public function test_archivo_de_5_mb_exactos_se_acepta(): void
    {
        $exacto = $this->subido('%PDF-'.str_repeat('a', 5 * 1024 * 1024 - 5), 'a.pdf', 'application/pdf');

        $this->subir('5', $exacto)->assertCreated();
    }

    // --- usuario sin cliente asociado ---

    public function test_usuario_sin_cliente_no_sube_y_ve_una_lista_vacia(): void
    {
        $huerfano = Usuario::factory()->create();
        $this->pagoDeAna();

        $this->actingAs($huerfano, 'sanctum');
        $r = $this->enviarMultipart(self::RUTA, ['archivo' => $this->pdf()], ['monto' => '5']);
        $this->error($r, 403, 'PROHIBIDO')->assertJsonPath('error.mensaje', 'Tu usuario no tiene un cliente asociado.');
        $this->assertSame(1, Archivo::count());

        $this->actingAs($huerfano, 'sanctum')->getJson(self::RUTA)->assertOk()->assertExactJson(['pagos' => []]);
        // Ni siquiera con un filtro de cliente puede ver algo.
        $this->actingAs($huerfano, 'sanctum')->getJson(self::RUTA."?clienteId={$this->ana->id}")->assertOk()->assertExactJson(['pagos' => []]);
    }

    public function test_el_usuario_sin_cliente_recibe_el_error_de_archivo_antes_que_el_de_cliente(): void
    {
        $this->actingAs(Usuario::factory()->create(), 'sanctum');

        $r = $this->enviarMultipart(self::RUTA, [], ['monto' => '5']);

        $this->error($r, 400, 'ARCHIVO_REQUERIDO');
    }

    // --- atomicidad de la subida ---

    public function test_si_falla_el_pago_no_queda_el_archivo_huerfano(): void
    {
        Pago::creating(function () {
            throw new RuntimeException('falla al guardar el pago');
        });

        $this->subir('5')->assertStatus(500);

        $this->assertSame(0, Archivo::count());
        $this->assertSame(0, Pago::count());
    }

    // --- aviso al subir ---

    public function test_subir_avisa_a_los_administradores_con_el_texto_de_node(): void
    {
        $this->fakeExpo();
        $this->tokenPush(Usuario::factory()->admin()->create(), 'ExponentPushToken[admin-1]');
        $this->tokenPush($this->ana->usuario, 'ExponentPushToken[ana-1]');

        $id = $this->subir('8')->assertCreated()->json('pago.id');

        $this->assertPush('ExponentPushToken[admin-1]', 'Nuevo comprobante', 'Ana subió un comprobante por $8.00.', ['tipo' => 'pago_nuevo', 'pagoId' => $id]);
    }

    public function test_expo_caido_no_impide_subir(): void
    {
        $this->tokenPush(Usuario::factory()->admin()->create(), 'ExponentPushToken[admin-1]');
        Http::fake(fn () => throw new ConnectionException('sin red'));

        $this->subir('8')->assertCreated();

        $this->assertSame(1, Pago::count());
    }

    // --- aprobar ---

    public function test_aprobar_registra_el_pago_baja_la_deuda_y_avisa_al_cliente(): void
    {
        $id = $this->pagoDeAna(8);
        $this->fakeExpo();
        $this->tokenPush($this->ana->usuario, 'ExponentPushToken[ana-1]');
        $this->tokenPush($this->beto->usuario, 'ExponentPushToken[beto-1]');
        $admin = Usuario::factory()->admin()->create();
        $r = $this->actingAs($admin, 'sanctum')->postJson(self::RUTA."/$id/aprobar")->assertOk();

        $pago = $r->json('pago');
        $this->assertSame('aprobado', $pago['estado']);
        $this->assertEquals(8, $pago['monto']);
        $this->assertSame($admin->id, $pago['revisadoPor']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $pago['revisadoEn']);
        $this->assertNull($pago['motivoRechazo']);
        $this->assertSame(12.0, $this->deuda());

        $movimiento = Movimiento::where('tipo', 'pago')->sole();
        $this->assertSame(
            [$this->ana->id, 'comprobante', (string) $id, "Comprobante #$id aprobado", $admin->id],
            [$movimiento->cliente_id, $movimiento->origen, $movimiento->referencia, $movimiento->descripcion, $movimiento->creado_por],
        );
        $this->assertSame(8.0, $movimiento->monto);
        $this->assertPush('ExponentPushToken[ana-1]', 'Tu pago fue aprobado', 'Registramos tu pago de $8.00. ¡Gracias!', ['tipo' => 'pago_aprobado', 'pagoId' => $id]);
    }

    public function test_aprobar_dos_veces_registra_un_solo_pago(): void
    {
        $id = $this->pagoDeAna(8);

        $this->admin()->postJson(self::RUTA."/$id/aprobar")->assertOk();
        $r = $this->error($this->admin()->postJson(self::RUTA."/$id/aprobar"), 409, 'PAGO_YA_REVISADO');

        $r->assertJsonPath('error.mensaje', 'El pago ya fue aprobado.')->assertJsonPath('error.detalles', ['estado' => 'aprobado']);
        $this->assertSame(1, Movimiento::where('tipo', 'pago')->count());
        $this->assertSame(12.0, $this->deuda());
    }

    public function test_aprobar_un_pago_ya_rechazado(): void
    {
        $id = $this->pagoDeAna(8);
        $this->admin()->postJson(self::RUTA."/$id/rechazar", ['motivo' => 'Ilegible'])->assertOk();

        $r = $this->error($this->admin()->postJson(self::RUTA."/$id/aprobar"), 409, 'PAGO_YA_REVISADO');

        $r->assertJsonPath('error.mensaje', 'El pago ya fue rechazado.')->assertJsonPath('error.detalles', ['estado' => 'rechazado']);
        $this->assertSame(0, Movimiento::where('tipo', 'pago')->count());
        $this->assertSame(20.0, $this->deuda());
        $this->assertSame('rechazado', Pago::find($id)->estado);
    }

    public function test_rechazar_un_pago_ya_aprobado(): void
    {
        $id = $this->pagoDeAna(8);
        $this->admin()->postJson(self::RUTA."/$id/aprobar")->assertOk();

        $r = $this->error($this->admin()->postJson(self::RUTA."/$id/rechazar", ['motivo' => 'Tarde']), 409, 'PAGO_YA_REVISADO');

        $r->assertJsonPath('error.mensaje', 'El pago ya fue aprobado.')->assertJsonPath('error.detalles', ['estado' => 'aprobado']);
        $pago = Pago::find($id);
        $this->assertSame('aprobado', $pago->estado);
        $this->assertNull($pago->motivo_rechazo);
        $this->assertSame(12.0, $this->deuda());
        $this->assertSame(1, Movimiento::where('tipo', 'pago')->count());
    }

    public function test_rechazar_dos_veces(): void
    {
        $id = $this->pagoDeAna(8);
        $this->admin()->postJson(self::RUTA."/$id/rechazar", ['motivo' => 'Ilegible'])->assertOk();

        $r = $this->error($this->admin()->postJson(self::RUTA."/$id/rechazar", ['motivo' => 'Otro motivo']), 409, 'PAGO_YA_REVISADO');

        $r->assertJsonPath('error.detalles', ['estado' => 'rechazado']);
        $this->assertSame('Ilegible', Pago::find($id)->motivo_rechazo);
    }

    public function test_la_deuda_baja_solo_al_aprobar(): void
    {
        $a = $this->pagoDeAna(5);
        $b = $this->pagoDeAna(7);
        $c = $this->pagoDeAna(3);
        $this->assertSame(20.0, $this->deuda());

        $this->admin()->postJson(self::RUTA."/$b/rechazar", ['motivo' => 'Ilegible'])->assertOk();
        $this->assertSame(20.0, $this->deuda());

        $this->admin()->postJson(self::RUTA."/$a/aprobar")->assertOk();
        $this->assertSame(15.0, $this->deuda());

        $this->admin()->postJson(self::RUTA."/$a/aprobar")->assertStatus(409);
        $this->admin()->postJson(self::RUTA."/$b/aprobar")->assertStatus(409);
        $this->assertSame(15.0, $this->deuda());

        $this->admin()->postJson(self::RUTA."/$c/aprobar")->assertOk();
        $this->assertSame(12.0, $this->deuda());
    }

    public function test_el_monto_del_movimiento_es_exacto_en_centavos(): void
    {
        $ids = [$this->pagoDeAna('0.10'), $this->pagoDeAna('0.20'), $this->pagoDeAna('4.35')];

        foreach ($ids as $id) {
            $this->admin()->postJson(self::RUTA."/$id/aprobar")->assertOk();
        }

        $this->assertSame(['0.10', '0.20', '4.35'], DB::table('movimientos')->where('tipo', 'pago')->orderBy('id')->pluck('monto')->all());
        $this->assertSame(15.35, $this->deuda());
    }

    public function test_si_falla_el_movimiento_el_pago_sigue_por_aprobar(): void
    {
        $id = $this->pagoDeAna(8);
        Movimiento::creating(function () {
            throw new RuntimeException('falla al anotar el movimiento');
        });
        $this->fakeExpo();
        $this->tokenPush($this->ana->usuario, 'ExponentPushToken[ana-1]');

        $this->admin()->postJson(self::RUTA."/$id/aprobar")->assertStatus(500);

        $pago = Pago::find($id);
        $this->assertSame('por_aprobar', $pago->estado);
        $this->assertNull($pago->revisado_por);
        $this->assertNull($pago->revisado_en);
        $this->assertSame(0, Movimiento::where('tipo', 'pago')->count());
        Http::assertNothingSent();
    }

    public function test_aprobar_un_pago_inexistente_es_404(): void
    {
        $this->error($this->admin()->postJson(self::RUTA.'/999999/aprobar'), 404, 'NO_ENCONTRADO')
            ->assertJsonPath('error.mensaje', 'El pago no existe.');
        $this->error($this->admin()->postJson(self::RUTA.'/999999/rechazar', ['motivo' => 'Ilegible']), 404, 'NO_ENCONTRADO')
            ->assertJsonPath('error.mensaje', 'El pago no existe.');
    }

    public function test_el_cliente_no_aprueba_ni_rechaza(): void
    {
        $id = $this->pagoDeAna(1);

        $this->error($this->comoCliente($this->ana)->postJson(self::RUTA."/$id/aprobar"), 403, 'PROHIBIDO');
        $this->error($this->comoCliente($this->ana)->postJson(self::RUTA."/$id/rechazar", ['motivo' => 'Ilegible']), 403, 'PROHIBIDO');
        $this->assertSame('por_aprobar', Pago::find($id)->estado);
    }

    public function test_un_fallo_de_expo_no_deshace_ni_falla_la_aprobacion(): void
    {
        $id = $this->pagoDeAna(8);
        $this->tokenPush($this->ana->usuario, 'ExponentPushToken[ana-1]');
        Http::fake(fn () => throw new ConnectionException('sin red'));

        $this->admin()->postJson(self::RUTA."/$id/aprobar")->assertOk()->assertJsonPath('pago.estado', 'aprobado');

        $this->assertSame('aprobado', Pago::find($id)->estado);
        $this->assertSame(12.0, $this->deuda());
    }

    // --- rechazar ---

    public function test_rechazar_exige_motivo_y_avisa_al_cliente_con_el_motivo(): void
    {
        $id = $this->subir('5', $this->pdf())->assertCreated()->json('pago.id');
        $this->fakeExpo();
        $this->tokenPush($this->ana->usuario, 'ExponentPushToken[ana-1]');

        $this->error($this->admin()->postJson(self::RUTA."/$id/rechazar", []), 400, 'VALIDACION');
        $this->assertSame('por_aprobar', Pago::find($id)->estado);
        Http::assertNothingSent();

        $admin = Usuario::factory()->admin()->create();
        $r = $this->actingAs($admin, 'sanctum')->postJson(self::RUTA."/$id/rechazar", ['motivo' => 'Captura ilegible'])->assertOk();

        $this->assertSame('rechazado', $r->json('pago.estado'));
        $this->assertSame('Captura ilegible', $r->json('pago.motivoRechazo'));
        $this->assertSame($admin->id, $r->json('pago.revisadoPor'));
        $this->assertNotNull($r->json('pago.revisadoEn'));
        $this->assertSame(20.0, $this->deuda());
        $this->assertSame(0, Movimiento::where('tipo', 'pago')->count());
        $this->assertPush('ExponentPushToken[ana-1]', 'Tu pago fue rechazado', 'Motivo: Captura ilegible', ['tipo' => 'pago_rechazado', 'pagoId' => $id]);
    }

    /** @return array<string, array{array}> */
    public static function motivosInvalidos(): array
    {
        return [
            'ausente' => [[]],
            'nulo' => [['motivo' => null]],
            'vacío' => [['motivo' => '']],
            'solo espacios' => [['motivo' => '     ']],
            'dos caracteres' => [['motivo' => 'ab']],
            'dos caracteres con espacios' => [['motivo' => '  ab  ']],
            'más de 300' => [['motivo' => str_repeat('a', 301)]],
            'número' => [['motivo' => 123]],
            'arreglo' => [['motivo' => ['x']]],
            'objeto' => [['motivo' => ['a' => 'b']]],
        ];
    }

    #[DataProvider('motivosInvalidos')]
    public function test_motivo_invalido_devuelve_400_y_no_cambia_el_pago(array $cuerpo): void
    {
        $id = $this->pagoDeAna(8);

        $r = $this->error($this->admin()->postJson(self::RUTA."/$id/rechazar", $cuerpo), 400, 'VALIDACION');

        $this->assertSame('motivo', $r->json('error.detalles.0.campo'));
        $this->assertSame('por_aprobar', Pago::find($id)->estado);
    }

    public function test_motivo_recortado_de_3_a_300_caracteres(): void
    {
        $uno = $this->pagoDeAna(1);
        $dos = $this->pagoDeAna(2);

        $this->admin()->postJson(self::RUTA."/$uno/rechazar", ['motivo' => '  abc  '])->assertOk()->assertJsonPath('pago.motivoRechazo', 'abc');
        $this->admin()->postJson(self::RUTA."/$dos/rechazar", ['motivo' => str_repeat('a', 300)])->assertOk();
    }

    public function test_el_motivo_se_valida_antes_que_la_existencia_del_pago(): void
    {
        $this->error($this->admin()->postJson(self::RUTA.'/999999/rechazar', []), 400, 'VALIDACION');
    }

    // --- consultas y filtros ---

    public function test_el_administrador_filtra_por_estado_y_por_cliente(): void
    {
        $a = $this->pagoDeAna(1);
        $b = $this->pagoDeAna(2);
        $c = $this->subir('3', null, [], $this->beto)->assertCreated()->json('pago.id');
        $this->admin()->postJson(self::RUTA."/$b/aprobar")->assertOk();

        $ids = fn (string $consulta) => array_column($this->admin()->getJson(self::RUTA.$consulta)->assertOk()->json('pagos'), 'id');

        $this->assertSame([$c, $b, $a], $ids(''));
        $this->assertSame([$c, $a], $ids('?estado=por_aprobar'));
        $this->assertSame([$b], $ids('?estado=aprobado'));
        $this->assertSame([], $ids('?estado=rechazado'));
        $this->assertSame([$b, $a], $ids("?clienteId={$this->ana->id}"));
        $this->assertSame([$a], $ids("?clienteId={$this->ana->id}&estado=por_aprobar"));
    }

    public function test_lista_del_mas_reciente_al_mas_antiguo_con_desempate_por_id(): void
    {
        $a = $this->pagoDeAna(1);
        $b = $this->pagoDeAna(2);
        $c = $this->pagoDeAna(3);
        $d = $this->pagoDeAna(4);
        $mismo = now()->subHour()->format('Y-m-d H:i:s.vP');
        Pago::whereKey([$b, $c])->update(['creado_en' => $mismo]);
        Pago::whereKey($a)->update(['creado_en' => now()->subDay()->format('Y-m-d H:i:s.vP')]);

        $ids = array_column($this->admin()->getJson(self::RUTA)->json('pagos'), 'id');

        $this->assertSame([$d, $c, $b, $a], $ids);
    }

    public function test_la_lista_no_hace_una_consulta_por_pago(): void
    {
        $contar = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->admin()->getJson(self::RUTA)->assertOk();
            $consultas = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $consultas;
        };
        $this->pagoDeAna(1);
        $con1 = $contar();
        foreach ([2, 3, 4, 5] as $monto) {
            $this->subir((string) $monto, null, [], $this->beto)->assertCreated();
        }

        $this->assertCount(5, $this->admin()->getJson(self::RUTA)->json('pagos'));
        $this->assertSame($con1, $contar());
    }

    /** @return array<string, array{string}> */
    public static function consultasInvalidas(): array
    {
        return [
            'estado desconocido' => ['?estado=pagado'],
            'estado vacío' => ['?estado='],
            'estado arreglo' => ['?estado[]=aprobado'],
            'clienteId texto' => ['?clienteId=abc'],
            'clienteId cero' => ['?clienteId=0'],
            'clienteId negativo' => ['?clienteId=-3'],
            'clienteId decimal' => ['?clienteId=1.5'],
            'clienteId fuera de rango' => ['?clienteId=2147483648'],
            'clienteId enorme' => ['?clienteId=99999999999999999999'],
            'clienteId arreglo' => ['?clienteId[]=1'],
        ];
    }

    #[DataProvider('consultasInvalidas')]
    public function test_filtros_invalidos_devuelven_400_nunca_500(string $consulta): void
    {
        $this->error($this->admin()->getJson(self::RUTA.$consulta), 400, 'VALIDACION');
        $this->error($this->comoCliente($this->ana)->getJson(self::RUTA.$consulta), 400, 'VALIDACION');
    }

    public function test_cliente_inexistente_en_el_filtro_da_lista_vacia(): void
    {
        $this->pagoDeAna(1);

        $this->admin()->getJson(self::RUTA.'?clienteId=2147483647')->assertOk()->assertExactJson(['pagos' => []]);
    }

    public function test_el_cliente_ve_solo_los_suyos_e_ignora_cliente_id(): void
    {
        $ana = $this->pagoDeAna(1);
        $beto = $this->subir('2', null, [], $this->beto)->assertCreated()->json('pago.id');

        $ids = fn (Cliente $yo, string $consulta = '') => array_column($this->comoCliente($yo)->getJson(self::RUTA.$consulta)->json('pagos'), 'id');

        $this->assertSame([$ana], $ids($this->ana));
        $this->assertSame([$ana], $ids($this->ana, "?clienteId={$this->beto->id}"));
        $this->assertSame([], $ids($this->ana, "?clienteId={$this->beto->id}&estado=aprobado"));
        $this->assertSame([$beto], $ids($this->beto, "?clienteId={$this->ana->id}"));
    }

    public function test_obtener_un_pago_como_dueno_y_como_administrador(): void
    {
        $id = $this->pagoDeAna(8);

        $propio = $this->comoCliente($this->ana)->getJson(self::RUTA."/$id")->assertOk()->json('pago');
        $admin = $this->admin()->getJson(self::RUTA."/$id")->assertOk()->json('pago');

        $this->assertSame($propio, $admin);
        $this->assertSame($id, $propio['id']);
        $this->assertSame('Ana', $propio['cliente']['nombre']);
    }

    public function test_id_no_numerico_es_ruta_no_encontrada(): void
    {
        $this->error($this->admin()->getJson(self::RUTA.'/abc'), 404, 'RUTA_NO_ENCONTRADA');
        $this->error($this->admin()->postJson(self::RUTA.'/abc/aprobar'), 404, 'RUTA_NO_ENCONTRADA');
        $this->error($this->admin()->postJson(self::RUTA.'/99999999999/rechazar', ['motivo' => 'Ilegible']), 404, 'RUTA_NO_ENCONTRADA');
    }

    // --- aislamiento entre clientes ---

    public function test_beto_no_ve_pagos_ni_archivos_de_ana(): void
    {
        $id = $this->pagoDeAna(8);
        $archivoId = Pago::find($id)->archivo_id;

        $inexistente = $this->comoCliente($this->beto)->getJson(self::RUTA.'/999999')->assertNotFound()->json();
        $ajeno = $this->comoCliente($this->beto)->getJson(self::RUTA."/$id")->assertNotFound()->json();

        $this->assertSame($inexistente, $ajeno);
        $this->assertSame('El pago no existe.', $ajeno['error']['mensaje']);
        $this->comoCliente($this->beto)->getJson(self::RUTA)->assertOk()->assertExactJson(['pagos' => []]);
        $this->comoCliente($this->beto)->getJson(self::RUTA."?clienteId={$this->ana->id}")->assertOk()->assertExactJson(['pagos' => []]);
        $this->comoCliente($this->beto)->getJson("/api/v1/archivos/$archivoId")->assertNotFound();
        Auth::forgetGuards();
        $this->withoutToken()->getJson("/api/v1/archivos/$archivoId")->assertNotFound();
        $this->comoCliente($this->ana)->getJson("/api/v1/archivos/$archivoId")->assertOk();
    }

    public function test_el_administrador_descarga_el_comprobante_privado(): void
    {
        $id = $this->pagoDeAna(8);
        $archivoId = Pago::find($id)->archivo_id;

        $this->admin()->get("/api/v1/archivos/$archivoId")->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_la_cuenta_de_beto_solo_muestra_lo_suyo(): void
    {
        $id = $this->pagoDeAna(8);
        $this->admin()->postJson(self::RUTA."/$id/aprobar")->assertOk();

        $r = $this->comoCliente($this->beto)->getJson('/api/v1/cuenta')->assertOk();

        $this->assertEquals(0, $r->json('deuda'));
        $this->assertSame([], $r->json('movimientos'));
        $this->assertSame($this->beto->id, $r->json('cliente.id'));
    }

    public function test_beto_no_puede_aprobar_ni_rechazar_el_pago_de_ana(): void
    {
        $id = $this->pagoDeAna(8);

        $this->error($this->comoCliente($this->beto)->postJson(self::RUTA."/$id/aprobar"), 403, 'PROHIBIDO');
        $this->assertSame('por_aprobar', Pago::find($id)->estado);
    }
}
