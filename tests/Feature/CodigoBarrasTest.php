<?php

namespace Tests\Feature;

use App\Models\MovimientoStock;
use App\Models\Producto;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Código de barras de los productos: formato, unicidad entre activos y traducción del choque a 409. */
class CodigoBarrasTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/productos';

    private const CODIGO = '2000000000015';

    private function crear(array $datos = []): TestResponse
    {
        return $this->comoAdmin()->postJson(self::URL, $datos + ['nombre' => 'Leche 1L', 'precio' => 1.05, 'stock' => 3]);
    }

    private function editar(int $id, array $cambios): TestResponse
    {
        return $this->comoAdmin()->patchJson(self::URL."/$id", $cambios);
    }

    private function assertCodigoEnUso(TestResponse $respuesta): void
    {
        $respuesta->assertStatus(409)->assertExactJson(['error' => [
            'codigo' => 'CODIGO_BARRAS_EN_USO', 'mensaje' => 'Ya existe un producto con ese código de barras.',
        ]]);
    }

    public function test_crear_guarda_el_codigo_y_lo_devuelve_tambien_en_la_lista(): void
    {
        $id = $this->crear(['codigoBarras' => self::CODIGO])->assertCreated()
            ->assertJsonPath('producto.codigoBarras', self::CODIGO)->json('producto.id');

        $lista = $this->comoCliente()->getJson(self::URL)->assertOk()->json('productos');
        $this->assertSame(self::CODIGO, collect($lista)->firstWhere('id', $id)['codigoBarras']);
    }

    public function test_el_codigo_es_opcional_y_varios_productos_pueden_no_tenerlo(): void
    {
        $this->crear()->assertCreated()->assertJsonPath('producto.codigoBarras', null);
        $this->crear(['codigoBarras' => null])->assertCreated()->assertJsonPath('producto.codigoBarras', null);
        $this->crear(['codigoBarras' => ''])->assertCreated()->assertJsonPath('producto.codigoBarras', null);
    }

    public function test_conserva_los_ceros_a_la_izquierda(): void
    {
        $this->crear(['codigoBarras' => '00012348'])->assertCreated()->assertJsonPath('producto.codigoBarras', '00012348');
        // Como texto, otro número de ceros es otro código.
        $this->crear(['codigoBarras' => '000012348'])->assertCreated();
    }

    public function test_editar_cambia_conserva_y_borra_el_codigo(): void
    {
        $id = $this->crear(['codigoBarras' => self::CODIGO])->json('producto.id');

        $this->editar($id, ['codigoBarras' => '20000004'])->assertOk()->assertJsonPath('producto.codigoBarras', '20000004');
        $this->editar($id, ['nombre' => 'Otro'])->assertOk()->assertJsonPath('producto.codigoBarras', '20000004');
        // Enviar el mismo código que ya tiene no es un duplicado.
        $this->editar($id, ['codigoBarras' => '20000004'])->assertOk();
        $this->editar($id, ['codigoBarras' => null])->assertOk()->assertJsonPath('producto.codigoBarras', null);
        $this->editar($id, ['codigoBarras' => '20000004'])->assertOk();
        $this->editar($id, ['codigoBarras' => ''])->assertOk()->assertJsonPath('producto.codigoBarras', null);
    }

    public static function codigosNoValidos(): array
    {
        return [
            'siete dígitos' => ['1234567'],
            'quince dígitos' => ['123456789012345'],
            'letras' => ['12345678A'],
            'guiones' => ['1234-5678'],
            'espacio en medio' => ['1234 5678'],
            'signo' => ['-12345678'],
            'dígitos que no son ASCII' => ['١٢٣٤٥٦٧٨'],
            // Un número ya habría perdido los ceros a la izquierda.
            'número' => [12345678],
            'booleano' => [true],
            'arreglo' => [['12345678']],
        ];
    }

    #[DataProvider('codigosNoValidos')]
    public function test_un_formato_no_valido_es_400(mixed $codigo): void
    {
        $id = Producto::factory()->create()->id;
        foreach ([$this->crear(['codigoBarras' => $codigo]), $this->editar($id, ['codigoBarras' => $codigo])] as $respuesta) {
            $respuesta->assertStatus(400)
                ->assertJsonPath('error.codigo', 'VALIDACION')
                ->assertJsonPath('error.detalles', [
                    ['campo' => 'codigoBarras', 'mensaje' => 'El código de barras debe tener entre 8 y 14 dígitos.'],
                ]);
        }
        $this->assertSame(1, Producto::count());
    }

    public function test_crear_con_un_codigo_en_uso_es_409_y_no_guarda_nada(): void
    {
        $this->crear(['codigoBarras' => self::CODIGO])->assertCreated();

        $this->assertCodigoEnUso($this->crear(['codigoBarras' => self::CODIGO]));

        $this->assertSame(1, Producto::count());
        $this->assertSame(1, MovimientoStock::count());
    }

    public function test_editar_a_un_codigo_en_uso_es_409_y_no_cambia_nada(): void
    {
        $this->crear(['codigoBarras' => self::CODIGO]);
        $id = $this->crear(['nombre' => 'Pan'])->json('producto.id');

        $this->assertCodigoEnUso($this->editar($id, ['nombre' => 'Pan integral', 'codigoBarras' => self::CODIGO]));

        $producto = Producto::find($id);
        $this->assertSame(['Pan', null], [$producto->nombre, $producto->codigo_barras]);
    }

    public function test_un_producto_dado_de_baja_libera_su_codigo_y_no_se_reactiva_si_esta_ocupado(): void
    {
        $viejo = $this->crear(['codigoBarras' => self::CODIGO])->json('producto.id');
        $this->comoAdmin()->deleteJson(self::URL."/$viejo")->assertOk()->assertJsonPath('producto.codigoBarras', self::CODIGO);
        $nuevo = $this->crear(['codigoBarras' => self::CODIGO])->assertCreated()->json('producto.id');

        $this->assertCodigoEnUso($this->editar($viejo, ['activo' => true]));
        $this->assertFalse(Producto::find($viejo)->activo);

        // Con otro código, o cuando el nuevo lo suelta, sí se puede reactivar.
        $this->editar($nuevo, ['codigoBarras' => null])->assertOk();
        $this->editar($viejo, ['activo' => true])->assertOk()->assertJsonPath('producto.codigoBarras', self::CODIGO);
    }

    public function test_reactivar_cambiando_el_codigo_en_la_misma_peticion(): void
    {
        $viejo = $this->crear(['codigoBarras' => self::CODIGO])->json('producto.id');
        $this->comoAdmin()->deleteJson(self::URL."/$viejo");
        $this->crear(['codigoBarras' => self::CODIGO]);

        $this->editar($viejo, ['activo' => true, 'codigoBarras' => '20000004'])->assertOk()
            ->assertJsonPath('producto.activo', true);
    }

    public function test_la_base_impide_el_duplicado_y_el_formato_aunque_se_salten_las_validaciones(): void
    {
        Producto::factory()->create(['codigo_barras' => self::CODIGO]);
        foreach (['23505' => self::CODIGO, '23514' => 'abc'] as $sqlstate => $codigo) {
            try {
                DB::transaction(fn () => Producto::factory()->create(['codigo_barras' => $codigo]));
                $this->fail('La base debía rechazarlo.');
            } catch (QueryException $e) {
                $this->assertSame((string) $sqlstate, $e->errorInfo[0]);
            }
        }
    }

    public function test_otra_violacion_de_unicidad_no_se_confunde_con_el_codigo(): void
    {
        DB::statement('CREATE UNIQUE INDEX prueba_nombre ON productos (nombre)');
        $this->crear()->assertCreated();

        $this->crear()->assertStatus(409)->assertJsonPath('error.codigo', 'CONFLICTO');
    }
}
