<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\PushToken;
use App\Models\Reserva;
use App\Models\Usuario;
use App\Services\CuentasServicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Repetir POST /reservas con la misma claveIdempotencia devuelve la reserva original. */
class ReservasIdempotentesTest extends TestCase
{
    use RefreshDatabase;

    private const RUTA = '/api/v1/reservas';

    private const CLAVE = '3f0c8a52-6f0e-4d0b-9a35-0c1d2e3f4a5b';

    private Cliente $ana;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        config(['manodura.reserva_horas_vencimiento' => 24, 'manodura.limite_credito_defecto' => 10]);
        $this->ana = Cliente::factory()->create(['usuario_id' => Usuario::factory()->create()->id]);
        $this->producto = Producto::factory()->create(['precio' => 2, 'stock' => 5]);
    }

    private function reservar(array $extra = [], int $cantidad = 2, ?Cliente $cliente = null): TestResponse
    {
        return $this->comoCliente($cliente ?? $this->ana)->postJson(self::RUTA, $extra + [
            'items' => [['productoId' => $this->producto->id, 'cantidad' => $cantidad]],
            'claveIdempotencia' => self::CLAVE,
        ]);
    }

    private function stock(): int
    {
        return $this->producto->fresh()->stock;
    }

    public function test_repetir_devuelve_200_con_la_misma_reserva_y_descuenta_y_avisa_una_sola_vez(): void
    {
        Http::fake(['*' => Http::response(['data' => [['status' => 'ok']]])]);
        PushToken::create(['usuario_id' => Usuario::factory()->admin()->create()->id, 'token' => 'ExponentPushToken[admin-1]']);

        $original = $this->reservar()->assertCreated()->json('reserva');
        $this->reservar()->assertOk()->assertExactJson(['reserva' => $original]);

        $this->assertSame(1, Reserva::count());
        $this->assertSame(1, MovimientoStock::count());
        $this->assertSame(3, $this->stock());
        Http::assertSentCount(1);
    }

    public function test_la_clave_no_distingue_mayusculas(): void
    {
        $id = $this->reservar()->json('reserva.id');
        $this->reservar(['claveIdempotencia' => strtoupper(self::CLAVE)])->assertOk()->assertJsonPath('reserva.id', $id);
    }

    public function test_un_contenido_distinto_devuelve_igualmente_la_original(): void
    {
        $original = $this->reservar(['nota' => 'Primera'])->json('reserva');

        $this->reservar(['nota' => 'Segunda'], cantidad: 1)->assertOk()->assertExactJson(['reserva' => $original]);
        $this->assertSame(3, $this->stock());
    }

    public function test_dos_clientes_pueden_usar_la_misma_clave(): void
    {
        $deAna = $this->reservar()->assertCreated()->json('reserva.id');
        $deBeto = $this->reservar(cliente: Cliente::factory()->create())->assertCreated()->json('reserva.id');

        $this->assertNotSame($deAna, $deBeto);
        $this->assertSame(1, $this->stock());
    }

    public function test_sin_clave_cada_peticion_crea_una_reserva(): void
    {
        foreach ([null, '', null] as $clave) {
            $this->reservar(['claveIdempotencia' => $clave], cantidad: 1)->assertCreated();
        }
        $this->assertSame(3, Reserva::count());
    }

    public static function clavesNoValidas(): array
    {
        return [
            'texto' => ['abc'],
            'sin guiones' => ['3f0c8a526f0e4d0b9a350c1d2e3f4a5b'],
            'letra fuera de rango' => ['3f0c8a52-6f0e-4d0b-9a35-0c1d2e3f4a5g'],
            'entre llaves' => ['{3f0c8a52-6f0e-4d0b-9a35-0c1d2e3f4a5b}'],
            'número' => [5],
            'booleano' => [true],
            'arreglo' => [[self::CLAVE]],
        ];
    }

    #[DataProvider('clavesNoValidas')]
    public function test_una_clave_no_valida_es_400(mixed $clave): void
    {
        $this->reservar(['claveIdempotencia' => $clave])->assertStatus(400)
            ->assertJsonPath('error.codigo', 'VALIDACION')
            ->assertJsonPath('error.detalles', [
                ['campo' => 'claveIdempotencia', 'mensaje' => 'La clave de idempotencia debe ser un UUID.'],
            ]);
        $this->assertSame(0, Reserva::count());
    }

    public function test_repetir_funciona_aunque_el_stock_se_haya_agotado_o_el_producto_se_dio_de_baja(): void
    {
        $id = $this->reservar(cantidad: 5)->json('reserva.id');
        $this->assertSame(0, $this->stock());

        $this->reservar(cantidad: 5)->assertOk()->assertJsonPath('reserva.id', $id);
        $this->producto->fresh()->update(['activo' => false]);
        $this->reservar(cantidad: 5)->assertOk()->assertJsonPath('reserva.id', $id);
    }

    public function test_repetir_funciona_aunque_la_deuda_supere_el_limite(): void
    {
        $id = $this->reservar()->json('reserva.id');
        $this->app->make(CuentasServicio::class)->anotar($this->ana->id, 'cargo', 10.01, 'manual', null, null, null);

        $this->reservar()->assertOk()->assertJsonPath('reserva.id', $id);
        $this->reservar(['claveIdempotencia' => null])->assertStatus(409)->assertJsonPath('error.codigo', 'LIMITE_CREDITO_SUPERADO');
    }

    public function test_repetir_funciona_aunque_la_hora_de_retiro_ya_haya_pasado(): void
    {
        $hora = ['horaRetiro' => now()->addHour()->toIso8601ZuluString()];
        $id = $this->reservar($hora)->assertCreated()->json('reserva.id');

        $this->travel(2)->hours();
        $this->reservar($hora)->assertOk()->assertJsonPath('reserva.id', $id);
    }

    public function test_la_reserva_original_se_devuelve_en_su_estado_actual(): void
    {
        $id = $this->reservar()->json('reserva.id');

        $this->travel(25)->hours();
        // Venció mientras la petición esperaba para repetirse: no se crea otra.
        $this->reservar()->assertOk()->assertJsonPath('reserva.id', $id)->assertJsonPath('reserva.estado', 'Vencida');
        $this->assertSame(5, $this->stock());
    }

    public function test_un_intento_rechazado_no_gasta_la_clave(): void
    {
        $this->reservar(cantidad: 6)->assertStatus(409)->assertJsonPath('error.codigo', 'STOCK_INSUFICIENTE');
        $this->reservar(cantidad: 5)->assertCreated();
    }

    public function test_editar_no_usa_la_clave(): void
    {
        $id = $this->reservar()->json('reserva.id');
        $this->comoCliente($this->ana)->putJson(self::RUTA."/$id", [
            'items' => [['productoId' => $this->producto->id, 'cantidad' => 1]], 'claveIdempotencia' => 'abc',
        ])->assertOk();

        $this->reservar()->assertOk()->assertJsonPath('reserva.id', $id);
    }
}
