<?php

namespace Tests\Feature;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Fecha de vencimiento y stock mínimo de los productos. */
class ProductosVencimientoTest extends TestCase
{
    use RefreshDatabase;

    private const RUTA = '/api/v1/productos';

    protected function setUp(): void
    {
        parent::setUp();
        config(['manodura.tienda_zona_horaria' => 'America/Guayaquil']);
        // 13 de diciembre, 12:00 en Guayaquil (UTC-5).
        $this->travelTo('2026-12-13T17:00:00Z');
    }

    private function crear(array $datos = []): array
    {
        return $this->comoAdmin()->postJson(self::RUTA, $datos + ['nombre' => 'Yogur', 'precio' => 0.9, 'stock' => 4])
            ->assertCreated()->json('producto');
    }

    public function test_crear_con_fecha_y_stock_minimo_los_devuelve_con_los_dias_que_faltan(): void
    {
        $producto = $this->crear(['fechaVencimiento' => '2026-12-20', 'stockMinimo' => 3]);

        $this->assertSame('2026-12-20', $producto['fechaVencimiento']);
        $this->assertSame(3, $producto['stockMinimo']);
        $this->assertSame(7, $producto['diasParaVencer']);
        $this->assertSame('2026-12-20', Producto::find($producto['id'])->fecha_vencimiento->format('Y-m-d'));
    }

    public function test_sin_los_campos_nuevos_quedan_en_null(): void
    {
        $producto = $this->crear();

        $this->assertNull($producto['fechaVencimiento']);
        $this->assertNull($producto['stockMinimo']);
        $this->assertNull($producto['diasParaVencer']);
    }

    public function test_se_permite_una_fecha_pasada_y_los_dias_son_negativos(): void
    {
        $this->assertSame(-3, $this->crear(['fechaVencimiento' => '2026-12-10'])['diasParaVencer']);
        $this->assertSame(0, $this->crear(['nombre' => 'Pan', 'fechaVencimiento' => '2026-12-13'])['diasParaVencer']);
    }

    public function test_patch_cambia_los_campos_y_null_los_borra(): void
    {
        $id = $this->crear(['fechaVencimiento' => '2026-12-20', 'stockMinimo' => 3])['id'];

        $this->comoAdmin()->patchJson(self::RUTA."/$id", ['nombre' => 'Yogur natural'])->assertOk()
            ->assertJsonPath('producto.fechaVencimiento', '2026-12-20')
            ->assertJsonPath('producto.stockMinimo', 3);
        $this->comoAdmin()->patchJson(self::RUTA."/$id", ['fechaVencimiento' => '2027-01-02', 'stockMinimo' => 0])->assertOk()
            ->assertJsonPath('producto.fechaVencimiento', '2027-01-02')
            ->assertJsonPath('producto.stockMinimo', 0)
            ->assertJsonPath('producto.diasParaVencer', 20);
        $this->comoAdmin()->patchJson(self::RUTA."/$id", ['fechaVencimiento' => null, 'stockMinimo' => null])->assertOk()
            ->assertJsonPath('producto.fechaVencimiento', null)
            ->assertJsonPath('producto.stockMinimo', null)
            ->assertJsonPath('producto.diasParaVencer', null);
    }

    public function test_el_cliente_tambien_ve_los_campos(): void
    {
        $id = $this->crear(['fechaVencimiento' => '2026-12-14'])['id'];

        $this->comoCliente()->getJson(self::RUTA."/$id")->assertOk()
            ->assertJsonPath('producto.fechaVencimiento', '2026-12-14')
            ->assertJsonPath('producto.diasParaVencer', 1);
    }

    public static function valoresInvalidos(): array
    {
        return [
            'fecha inexistente' => ['fechaVencimiento', '2026-02-30'],
            'fecha con otro formato' => ['fechaVencimiento', '20/12/2026'],
            'fecha con hora' => ['fechaVencimiento', '2026-12-20T10:00:00Z'],
            'fecha como número' => ['fechaVencimiento', 20261220],
            'fecha como lista' => ['fechaVencimiento', ['2026-12-20']],
            'fecha del año 0' => ['fechaVencimiento', '0000-01-01'],
            'fecha demasiado lejana' => ['fechaVencimiento', '2100-01-01'],
            'stock mínimo negativo' => ['stockMinimo', -1],
            'stock mínimo enorme' => ['stockMinimo', 100001],
            'stock mínimo decimal' => ['stockMinimo', 1.5],
            'stock mínimo texto' => ['stockMinimo', 'tres'],
            'stock mínimo lista' => ['stockMinimo', [3]],
        ];
    }

    #[DataProvider('valoresInvalidos')]
    public function test_valores_invalidos_devuelven_400_en_el_campo(string $campo, mixed $valor): void
    {
        $id = $this->crear()['id'];

        foreach ([['postJson', self::RUTA, ['nombre' => 'Otro', 'precio' => 1]], ['patchJson', self::RUTA."/$id", []]] as [$metodo, $ruta, $base]) {
            $this->comoAdmin()->$metodo($ruta, $base + [$campo => $valor])
                ->assertStatus(400)
                ->assertJsonPath('error.codigo', 'VALIDACION')
                ->assertJsonPath('error.detalles.0.campo', $campo);
        }
        $this->assertSame(1, Producto::count());
    }

    public function test_los_limites_del_stock_minimo_se_aceptan(): void
    {
        $this->assertSame(0, $this->crear(['stockMinimo' => 0])['stockMinimo']);
        $this->assertSame(100000, $this->crear(['nombre' => 'Otro', 'stockMinimo' => 100000])['stockMinimo']);
    }

    public function test_cerca_de_medianoche_cuenta_el_dia_de_la_tienda_no_el_de_utc(): void
    {
        $id = $this->crear(['fechaVencimiento' => '2026-12-14'])['id'];

        // 23:59 del 13 en Guayaquil: en UTC ya es el 14, pero falta un día.
        $this->travelTo('2026-12-14T04:59:00Z');
        $this->comoAdmin()->getJson(self::RUTA."/$id")->assertJsonPath('producto.diasParaVencer', 1);

        // 00:00 del 14 en Guayaquil: vence hoy.
        $this->travelTo('2026-12-14T05:00:00Z');
        $this->comoAdmin()->getJson(self::RUTA."/$id")->assertJsonPath('producto.diasParaVencer', 0);

        // Otra zona horaria cambia el "hoy" de la tienda.
        config(['manodura.tienda_zona_horaria' => 'Asia/Tokyo']);
        $this->travelTo('2026-12-13T16:00:00Z'); // 01:00 del 14 en Tokio
        $this->comoAdmin()->getJson(self::RUTA."/$id")->assertJsonPath('producto.diasParaVencer', 0);
    }
}
