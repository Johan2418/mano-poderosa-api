<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\Producto;
use App\Models\Reserva;
use App\Models\Usuario;
use App\Services\CuentasServicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\SubeArchivos;
use Tests\TestCase;

class EntregasTest extends TestCase
{
    use RefreshDatabase, SubeArchivos;

    private const CODIGO = '0042';

    private Cliente $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = Cliente::factory()->create(['nombre' => 'Ana', 'usuario_id' => Usuario::factory()->create()->id]);
    }

    /** Reserva "Lista para retirar" de $cantidad unidades a $precio cada una. */
    private function lista(int $cantidad = 5, float $precio = 1.20, string $estado = 'Lista para retirar', string $codigo = self::CODIGO): Reserva
    {
        $producto = Producto::factory()->create(['stock' => 10]);
        $reserva = Reserva::factory()->create(['cliente_id' => $this->ana->id, 'estado' => $estado, 'codigo' => $codigo]);
        $reserva->items()->create(['producto_id' => $producto->id, 'nombre' => 'Agua', 'precio' => $precio, 'cantidad' => $cantidad]);

        return $reserva;
    }

    private function entregar(Reserva|int $reserva, array $cuerpo): TestResponse
    {
        $id = $reserva instanceof Reserva ? $reserva->id : $reserva;

        return $this->comoAdmin()->postJson("/api/v1/reservas/$id/entregar", $cuerpo);
    }

    private function error(TestResponse $respuesta, int $estado, string $codigo): TestResponse
    {
        return $respuesta->assertStatus($estado)->assertJsonPath('error.codigo', $codigo);
    }

    private function deuda(): float
    {
        return $this->app->make(CuentasServicio::class)->deuda($this->ana->id);
    }

    private function sinCambios(Reserva $reserva): void
    {
        $this->assertSame('Lista para retirar', $reserva->fresh()->estado);
        $this->assertSame(0, Movimiento::count());
    }

    // --- código y estado ---

    public function test_codigo_incorrecto_no_entrega_ni_revela_el_correcto(): void
    {
        $reserva = $this->lista();

        $r = $this->error($this->entregar($reserva, ['codigo' => '0043', 'formaPago' => 'efectivo']), 409, 'CODIGO_INCORRECTO');

        $this->assertStringNotContainsString(self::CODIGO, $r->getContent());
        $this->sinCambios($reserva);
    }

    public function test_solo_desde_lista_para_retirar(): void
    {
        foreach (['Pendiente', 'En preparación', 'Entregada', 'Cancelada', 'Vencida'] as $i => $estado) {
            $reserva = $this->lista(estado: $estado, codigo: sprintf('%04d', 200 + $i));
            $r = $this->error($this->entregar($reserva, ['codigo' => $reserva->codigo, 'formaPago' => 'efectivo']), 409, 'TRANSICION_INVALIDA');
            $r->assertJsonPath('error.detalles.estadoActual', $estado);
            $this->assertStringNotContainsString($reserva->codigo, $r->getContent());
        }
        $this->assertSame(0, Movimiento::count());
    }

    public function test_el_estado_se_revisa_antes_que_el_codigo(): void
    {
        $reserva = $this->lista(estado: 'Pendiente');

        $this->error($this->entregar($reserva, ['codigo' => '9999', 'formaPago' => 'efectivo']), 409, 'TRANSICION_INVALIDA');
    }

    public function test_una_segunda_entrega_no_crea_movimientos(): void
    {
        $reserva = $this->lista();
        $this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'efectivo'])->assertOk();

        $this->error($this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'efectivo']), 409, 'TRANSICION_INVALIDA');
        $this->assertSame(2, Movimiento::count());
    }

    public function test_si_el_estado_cambia_antes_de_guardar_no_se_entrega_ni_se_anota_nada(): void
    {
        $reserva = $this->lista();
        $hecho = false;
        // Simula un cambio de estado entre la comprobación y el UPDATE de la entrega.
        DB::beforeExecuting(function (string $sql) use (&$hecho, $reserva) {
            if (! $hecho && str_contains($sql, '"entregada_en"')) {
                $hecho = true;
                DB::table('reservas')->where('id', $reserva->id)->update(['estado' => 'Cancelada']);
            }
        });

        $this->error($this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'efectivo']), 409, 'TRANSICION_INVALIDA');

        $this->assertTrue($hecho);
        // La transacción entera se deshizo (también el cambio simulado).
        $this->assertSame('Lista para retirar', $reserva->fresh()->estado);
        $this->assertNull($reserva->fresh()->forma_pago);
        $this->assertSame(0, Movimiento::count());
    }

    public function test_el_codigo_conserva_los_ceros_y_se_compara_como_texto(): void
    {
        $reserva = $this->lista();

        // 42 como número o "42" no son el código "0042".
        $this->error($this->entregar($reserva, ['codigo' => 42, 'formaPago' => 'efectivo']), 400, 'VALIDACION');
        $this->error($this->entregar($reserva, ['codigo' => '42', 'formaPago' => 'efectivo']), 400, 'VALIDACION');
        $this->sinCambios($reserva);

        $this->entregar($reserva, ['codigo' => '0042', 'formaPago' => 'efectivo'])->assertOk();
    }

    public static function codigosInvalidos(): array
    {
        return [
            'número' => [4242],
            'tres dígitos' => ['424'],
            'cinco dígitos' => ['00424'],
            'salto de línea final' => ["0042\n"],
            'espacio inicial' => [' 0042'],
            'espacio final' => ['0042 '],
            'dígitos de otro alfabeto' => ['００４２'],
            'letras' => ['abcd'],
            'arreglo' => [['0042']],
            'objeto' => [['a' => '0042']],
            'nulo' => [null],
            'vacío' => [''],
            'booleano' => [true],
        ];
    }

    #[DataProvider('codigosInvalidos')]
    public function test_codigo_con_formato_invalido_devuelve_400(mixed $codigo): void
    {
        $reserva = $this->lista();

        $this->error($this->entregar($reserva, ['codigo' => $codigo, 'formaPago' => 'efectivo']), 400, 'VALIDACION')
            ->assertJsonPath('error.detalles.0.campo', 'codigo');
        $this->sinCambios($reserva);
    }

    public function test_falta_el_codigo(): void
    {
        $this->error($this->entregar($this->lista(), ['formaPago' => 'efectivo']), 400, 'VALIDACION')
            ->assertJsonPath('error.detalles.0.campo', 'codigo');
    }

    // --- forma de pago ---

    public function test_efectivo_genera_cargo_y_pago_iguales_y_no_devuelve_stock(): void
    {
        $reserva = $this->lista(5);
        $stock = Producto::find($reserva->items()->first()->producto_id)->stock;

        $r = $this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'efectivo'])->assertOk();

        $r->assertJsonPath('reserva.estado', 'Entregada')
            ->assertJsonPath('reserva.formaPago', 'efectivo')
            ->assertJsonPath('reserva.montoPagado', 6)
            ->assertJsonPath('reserva.comprobanteArchivoId', null)
            ->assertJsonMissingPath('reserva.codigo');
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $r->json('reserva.entregadaEn'));
        $this->assertSame(0.0, $this->deuda());
        $this->assertEquals(
            [['cargo', 'reserva', 6, (string) $reserva->id], ['pago', 'entrega', 6, (string) $reserva->id]],
            Movimiento::orderBy('id')->get()->map(fn ($m) => [$m->tipo, $m->origen, $m->monto, $m->referencia])->all(),
        );
        $this->assertSame($this->ana->id, Movimiento::first()->cliente_id);
        $this->assertSame($stock, Producto::find($reserva->items()->first()->producto_id)->stock);
        $fresca = $reserva->fresh();
        $this->assertNotNull($fresca->entregada_en);
        $this->assertNotNull($fresca->entregada_por);
        // Entregada es un estado final.
        $this->error($this->comoAdmin()->postJson("/api/v1/reservas/{$reserva->id}/cancelar"), 409, 'TRANSICION_INVALIDA');
    }

    public function test_la_respuesta_para_el_cliente_si_incluye_su_codigo(): void
    {
        $reserva = $this->lista();
        $this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'efectivo'])->assertOk();

        $this->comoCliente($this->ana)->getJson("/api/v1/reservas/{$reserva->id}")
            ->assertJsonPath('reserva.codigo', self::CODIGO)
            ->assertJsonPath('reserva.formaPago', 'efectivo');
    }

    public function test_transferencia_con_comprobante_adjunto(): void
    {
        $reserva = $this->lista(2);
        $admin = $this->comoAdmin();
        $archivo = $this->enviarMultipart('/api/v1/archivos', ['archivo' => $this->subido('%PDF-1.4 captura', 'c.pdf', 'application/pdf')])
            ->assertCreated()->json('archivo.id');

        $admin->postJson("/api/v1/reservas/{$reserva->id}/entregar", [
            'codigo' => self::CODIGO, 'formaPago' => 'transferencia', 'comprobanteArchivoId' => $archivo,
        ])->assertOk()->assertJsonPath('reserva.comprobanteArchivoId', $archivo)->assertJsonPath('reserva.montoPagado', 2.4);
        $this->assertSame(0.0, $this->deuda());
    }

    public function test_comprobante_inexistente_devuelve_404_y_no_entrega(): void
    {
        $reserva = $this->lista();

        $this->error($this->entregar($reserva, [
            'codigo' => self::CODIGO, 'formaPago' => 'transferencia', 'comprobanteArchivoId' => 999999,
        ]), 404, 'NO_ENCONTRADO');
        $this->sinCambios($reserva);
    }

    public function test_el_comprobante_se_revisa_despues_del_monto(): void
    {
        $this->error($this->entregar($this->lista(), [
            'codigo' => self::CODIGO, 'formaPago' => 'parcial', 'montoPagado' => 6, 'comprobanteArchivoId' => 999999,
        ]), 400, 'MONTO_PAGADO_INVALIDO');
    }

    public function test_credito_solo_genera_cargo_y_la_deuda_sube(): void
    {
        $reserva = $this->lista(5);

        $this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'credito'])
            ->assertOk()->assertJsonPath('reserva.montoPagado', 0);

        $this->assertSame(6.0, $this->deuda());
        $this->assertSame(['cargo'], Movimiento::pluck('tipo')->all());
    }

    public function test_parcial_deja_la_diferencia_como_deuda(): void
    {
        $reserva = $this->lista(5);

        $this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'parcial', 'montoPagado' => 2.5])
            ->assertOk()->assertJsonPath('reserva.montoPagado', 2.5)->assertJsonPath('reserva.formaPago', 'parcial');

        $this->assertSame(3.5, $this->deuda());
    }

    public static function pagosParcialesInvalidos(): array
    {
        return [
            'sin monto' => [[]],
            'igual al total' => [['montoPagado' => 6]],
            'mayor al total' => [['montoPagado' => 7]],
            'igual al total en texto' => [['montoPagado' => '6.00']],
            'se redondea al total' => [['montoPagado' => 5.999]],
        ];
    }

    #[DataProvider('pagosParcialesInvalidos')]
    public function test_parcial_con_monto_fuera_de_rango_devuelve_monto_pagado_invalido(array $monto): void
    {
        $reserva = $this->lista(5);

        $r = $this->error($this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'parcial'] + $monto), 400, 'MONTO_PAGADO_INVALIDO');

        $r->assertJsonPath('error.detalles.total', 6);
        $this->assertStringNotContainsString(self::CODIGO, $r->getContent());
        $this->sinCambios($reserva);
    }

    public static function montosNoPositivos(): array
    {
        return [
            'cero' => [0], 'negativo' => [-1], 'menos de medio centavo' => [0.004], 'nulo' => [null],
            'texto' => ['abc'], 'arreglo' => [[1]], 'más del máximo' => [10000000000],
        ];
    }

    #[DataProvider('montosNoPositivos')]
    public function test_un_monto_no_positivo_o_mal_formado_es_validacion_con_cualquier_forma_de_pago(mixed $monto): void
    {
        foreach (['parcial', 'efectivo', 'credito'] as $i => $forma) {
            $reserva = $this->lista(5, codigo: sprintf('%04d', 100 + $i));
            $this->error($this->entregar($reserva, ['codigo' => $reserva->codigo, 'formaPago' => $forma, 'montoPagado' => $monto]), 400, 'VALIDACION')
                ->assertJsonPath('error.detalles.0.campo', 'montoPagado');
            $this->sinCambios($reserva);
        }
    }

    public function test_el_monto_se_compara_en_centavos(): void
    {
        // 3 × 0.10 = 0.30: en coma flotante 0.1 + 0.2 ≠ 0.3, en centavos son 30 y 30.
        $reserva = $this->lista(3, 0.10);
        $this->error($this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'parcial', 'montoPagado' => 0.3]), 400, 'MONTO_PAGADO_INVALIDO');

        $this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'parcial', 'montoPagado' => 0.29])
            ->assertOk()->assertJsonPath('reserva.montoPagado', 0.29);
        $this->assertSame(0.01, $this->deuda());
    }

    public function test_el_monto_se_ignora_si_la_forma_de_pago_no_es_parcial(): void
    {
        $efectivo = $this->lista(5);
        $this->entregar($efectivo, ['codigo' => self::CODIGO, 'formaPago' => 'efectivo', 'montoPagado' => 99])
            ->assertOk()->assertJsonPath('reserva.montoPagado', 6);
        $credito = $this->lista(5, codigo: '0043');
        $this->entregar($credito, ['codigo' => '0043', 'formaPago' => 'credito', 'montoPagado' => 99])
            ->assertOk()->assertJsonPath('reserva.montoPagado', 0);

        $this->assertSame(6.0, $this->deuda());
    }

    public function test_el_monto_acepta_un_numero_en_texto(): void
    {
        $this->entregar($this->lista(5), ['codigo' => self::CODIGO, 'formaPago' => 'parcial', 'montoPagado' => '2.5'])
            ->assertOk()->assertJsonPath('reserva.montoPagado', 2.5);
    }

    public static function cuerposInvalidos(): array
    {
        return [
            'sin forma de pago' => [['codigo' => self::CODIGO], 'formaPago'],
            'forma desconocida' => [['codigo' => self::CODIGO, 'formaPago' => 'bitcoin'], 'formaPago'],
            'forma como arreglo' => [['codigo' => self::CODIGO, 'formaPago' => ['efectivo']], 'formaPago'],
            'forma en mayúsculas' => [['codigo' => self::CODIGO, 'formaPago' => 'Efectivo'], 'formaPago'],
            'comprobante en texto' => [['codigo' => self::CODIGO, 'formaPago' => 'efectivo', 'comprobanteArchivoId' => 'x'], 'comprobanteArchivoId'],
            'comprobante cero' => [['codigo' => self::CODIGO, 'formaPago' => 'efectivo', 'comprobanteArchivoId' => 0], 'comprobanteArchivoId'],
            'comprobante fuera de rango' => [['codigo' => self::CODIGO, 'formaPago' => 'efectivo', 'comprobanteArchivoId' => 2147483648], 'comprobanteArchivoId'],
            'comprobante decimal' => [['codigo' => self::CODIGO, 'formaPago' => 'efectivo', 'comprobanteArchivoId' => 1.5], 'comprobanteArchivoId'],
        ];
    }

    #[DataProvider('cuerposInvalidos')]
    public function test_cuerpo_invalido_devuelve_400(array $cuerpo, string $campo): void
    {
        $reserva = $this->lista();

        $this->error($this->entregar($reserva, $cuerpo), 400, 'VALIDACION')->assertJsonPath('error.detalles.0.campo', $campo);
        $this->sinCambios($reserva);
    }

    public function test_el_comprobante_puede_ser_nulo(): void
    {
        $this->entregar($this->lista(), ['codigo' => self::CODIGO, 'formaPago' => 'efectivo', 'comprobanteArchivoId' => null])
            ->assertOk()->assertJsonPath('reserva.comprobanteArchivoId', null);
    }

    // --- permisos ---

    public function test_solo_el_administrador_entrega(): void
    {
        $reserva = $this->lista();
        $cuerpo = ['codigo' => self::CODIGO, 'formaPago' => 'efectivo'];

        $this->postJson("/api/v1/reservas/{$reserva->id}/entregar", $cuerpo)->assertUnauthorized();
        $this->error($this->comoCliente($this->ana)->postJson("/api/v1/reservas/{$reserva->id}/entregar", $cuerpo), 403, 'PROHIBIDO');
        $this->sinCambios($reserva);
    }

    public function test_reserva_inexistente_o_id_invalido(): void
    {
        $cuerpo = ['codigo' => self::CODIGO, 'formaPago' => 'efectivo'];

        $this->error($this->entregar(999999, $cuerpo), 404, 'NO_ENCONTRADO');
        $this->error($this->comoAdmin()->postJson('/api/v1/reservas/abc/entregar', $cuerpo), 404, 'RUTA_NO_ENCONTRADA');
    }

    // --- atomicidad y registro ---

    public function test_si_falla_el_pago_no_queda_la_entrega_ni_el_cargo(): void
    {
        $reserva = $this->lista();
        $inserciones = 0;
        DB::beforeExecuting(function (string $sql) use (&$inserciones) {
            if (str_contains($sql, 'insert into "movimientos"') && ++$inserciones === 2) {
                throw new RuntimeException('base caída');
            }
        });

        $this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'efectivo'])->assertStatus(500);

        $this->assertSame(2, $inserciones);
        $fresca = $reserva->fresh();
        $this->assertSame('Lista para retirar', $fresca->estado);
        $this->assertNull($fresca->forma_pago);
        $this->assertSame(0, Movimiento::count());
    }

    public function test_el_codigo_nunca_se_escribe_en_el_log(): void
    {
        $reserva = $this->lista();
        $escrito = [];
        Log::listen(function ($mensaje) use (&$escrito) {
            $escrito[] = $mensaje->message.json_encode($mensaje->context);
        });

        $this->entregar($reserva, ['codigo' => '0043', 'formaPago' => 'efectivo'])->assertStatus(409);
        $this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'credito', 'comprobanteArchivoId' => 999999])->assertStatus(404);
        // Un fallo real sí se registra: el reporte de la excepción no debe contener el código.
        $inserciones = 0;
        DB::beforeExecuting(function (string $sql) use (&$inserciones) {
            if (str_contains($sql, 'insert into "movimientos"') && ++$inserciones === 2) {
                throw new RuntimeException('base caída');
            }
        });
        $this->entregar($reserva, ['codigo' => self::CODIGO, 'formaPago' => 'efectivo'])->assertStatus(500);

        $this->assertNotEmpty($escrito);
        $this->assertStringContainsString('base caída', implode('|', $escrito));
        $this->assertStringNotContainsString(self::CODIGO, implode('|', $escrito));
        $this->assertStringNotContainsString('0043', implode('|', $escrito));
    }

    public function test_el_limite_de_credito_se_aplica_tras_entregar_a_credito(): void
    {
        config(['manodura.limite_credito_defecto' => 10]);
        $this->entregar($this->lista(10), ['codigo' => self::CODIGO, 'formaPago' => 'credito'])->assertOk();

        $this->error($this->comoCliente($this->ana)->postJson('/api/v1/reservas', ['items' => [['productoId' => Producto::first()->id, 'cantidad' => 1]]]), 409, 'LIMITE_CREDITO_SUPERADO')
            ->assertJsonPath('error.detalles', ['deuda' => 12, 'limiteCredito' => 10]);
    }
}
