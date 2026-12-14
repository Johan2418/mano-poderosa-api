<?php

namespace Tests\Feature;

use App\Exceptions\ErrorApp;
use App\Models\Archivo;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Services\StockServicio;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SubeArchivos;
use Tests\TestCase;

class ProductosTest extends TestCase
{
    use RefreshDatabase, SubeArchivos;

    private const MAX_INT = 2147483647;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function crear(array $datos = []): int
    {
        return $this->comoAdmin()->postJson('/api/v1/productos', $datos + ['nombre' => 'Leche 1L', 'precio' => 1.05, 'stock' => 3])
            ->assertCreated()->json('producto.id');
    }

    private function movimientos(int $id): array
    {
        return $this->comoAdmin()->getJson("/api/v1/productos/$id/movimientos-stock")->assertOk()->json('movimientos');
    }

    private function subirImagen(int|string $id, ?UploadedFile $archivo): TestResponse
    {
        return $this->enviarMultipart("/api/v1/productos/$id/imagen", $archivo ? ['archivo' => $archivo] : []);
    }

    // --- catálogo ---

    public function test_lista_los_5_productos_iniciales_con_precio_numerico(): void
    {
        $r = $this->comoCliente()->getJson('/api/v1/productos')->assertOk();
        $this->assertCount(5, $r->json('productos'));
        $papas = collect($r->json('productos'))->firstWhere('id', 3);
        $this->assertSame('Papas fritas', $papas['nombre']);
        $this->assertSame(1.75, $papas['precio']);
        $this->assertSame(4, $papas['stock']);
        $this->assertSame(
            ['id', 'nombre', 'codigoBarras', 'precio', 'stock', 'imagenUrl', 'latitud', 'longitud', 'precision', 'activo', 'fechaVencimiento', 'stockMinimo', 'diasParaVencer', 'creadoEn', 'actualizadoEn'],
            array_keys($papas),
        );
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $papas['creadoEn']);
    }

    public function test_sin_token_devuelve_401(): void
    {
        $this->getJson('/api/v1/productos')->assertUnauthorized();
    }

    public function test_un_cliente_no_puede_crear_productos(): void
    {
        $this->comoCliente()->postJson('/api/v1/productos', ['nombre' => 'X', 'precio' => 1])
            ->assertForbidden()->assertJsonPath('error.codigo', 'PROHIBIDO');
    }

    public function test_la_lista_se_ordena_por_nombre_y_luego_id(): void
    {
        $primero = $this->crear(['nombre' => 'Repetido']);
        $segundo = $this->crear(['nombre' => 'Repetido']);

        $lista = $this->comoCliente()->getJson('/api/v1/productos')->json('productos');
        $this->assertSame(
            Producto::orderBy('nombre')->orderBy('id')->pluck('id')->all(),
            array_column($lista, 'id'),
        );
        $ids = array_column($lista, 'id');
        $this->assertLessThan(array_search($segundo, $ids), array_search($primero, $ids));
    }

    // --- administración ---

    public function test_crear_valida_los_campos(): void
    {
        $url = '/api/v1/productos';
        $this->comoAdmin()->postJson($url, ['nombre' => 'Malo', 'precio' => 0])->assertStatus(400)
            ->assertJsonPath('error.codigo', 'VALIDACION')->assertJsonPath('error.detalles.0.campo', 'precio');
        $this->comoAdmin()->postJson($url, ['nombre' => 'Malo', 'precio' => 1, 'stock' => -1])->assertStatus(400)
            ->assertJsonPath('error.detalles.0.mensaje', 'El stock no puede ser negativo.');
        $this->comoAdmin()->postJson($url, ['nombre' => '  ', 'precio' => 1])->assertStatus(400)
            ->assertJsonPath('error.detalles.0.mensaje', 'El nombre es obligatorio.');
        $malos = [
            ['nombre' => 'Malo', 'precio' => 1, 'stock' => 1.5],
            ['nombre' => 'Malo', 'precio' => 1, 'stock' => self::MAX_INT + 1],
            ['nombre' => str_repeat('a', 121), 'precio' => 1],
            ['nombre' => ['x'], 'precio' => 1],
            ['nombre' => 'Malo', 'precio' => [1]],
            ['nombre' => 'Malo'],
            ['nombre' => 'Malo', 'precio' => 'abc'],
            ['nombre' => 'Malo', 'precio' => 10000000000],
            ['nombre' => 'Malo', 'precio' => true],
            ['nombre' => 'Malo', 'precio' => 1, 'latitud' => 'x'],
            ['nombre' => 'Malo', 'precio' => 1, 'precision' => [1]],
            ['nombre' => 'Malo', 'precio' => 1, 'imagenUrl' => str_repeat('a', 501)],
            ['nombre' => 'Malo', 'precio' => 1, 'imagenUrl' => 5],
        ];
        foreach ($malos as $cuerpo) {
            $this->comoAdmin()->postJson($url, $cuerpo)->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
        }
        $this->assertSame(0, Producto::where('nombre', 'Malo')->count());
    }

    public function test_precio_se_redondea_a_dos_decimales_y_debe_quedar_mayor_que_cero(): void
    {
        // Igual que Math.round(n * 100) / 100: 1.005 * 100 es 100.49999999999999.
        $this->assertSame(1.0, (float) $this->comoAdmin()->postJson('/api/v1/productos', ['nombre' => 'A', 'precio' => 1.005])->json('producto.precio'));
        $this->assertSame(1.01, $this->comoAdmin()->postJson('/api/v1/productos', ['nombre' => 'A2', 'precio' => 1.006])->json('producto.precio'));
        $this->assertSame(1.1, $this->comoAdmin()->postJson('/api/v1/productos', ['nombre' => 'B', 'precio' => '1.104'])->json('producto.precio'));
        $this->assertEquals(9999999999, $this->comoAdmin()->postJson('/api/v1/productos', ['nombre' => 'C', 'precio' => 9999999999])->json('producto.precio'));
        $this->comoAdmin()->postJson('/api/v1/productos', ['nombre' => 'D', 'precio' => 0.004])->assertStatus(400)
            ->assertJsonPath('error.detalles.0.mensaje', 'Debe ser mayor que 0.');
        $this->comoAdmin()->postJson('/api/v1/productos', ['nombre' => 'E', 'precio' => -1])->assertStatus(400);
    }

    public function test_crear_registra_movimiento_de_alta(): void
    {
        $r = $this->comoAdmin()->postJson('/api/v1/productos', [
            'nombre' => 'Leche 1L', 'precio' => '1.05', 'stock' => 3, 'latitud' => -0.18, 'longitud' => -78.47, 'activo' => false,
        ])->assertCreated();
        $this->assertSame('Leche 1L', $r->json('producto.nombre'));
        $this->assertSame(1.05, $r->json('producto.precio'));
        $this->assertSame(3, $r->json('producto.stock'));
        $this->assertTrue($r->json('producto.activo'), 'activo no se acepta al crear.');
        $this->assertSame(-0.18, $r->json('producto.latitud'));
        $this->assertNull($r->json('producto.imagenUrl'));
        $this->assertNull($r->json('producto.precision'));

        $mov = $this->movimientos($r->json('producto.id'))[0];
        $this->assertSame(['alta', 3, 3], [$mov['motivo'], $mov['delta'], $mov['stockResultante']]);
        $this->assertSame(
            ['id', 'productoId', 'delta', 'stockResultante', 'motivo', 'referencia', 'usuarioId', 'creadoEn'],
            array_keys($mov),
        );
        $this->assertNotNull($mov['usuarioId']);
    }

    public function test_stock_por_defecto_es_cero_y_acepta_texto_numerico(): void
    {
        $this->assertSame(0, $this->comoAdmin()->postJson('/api/v1/productos', ['nombre' => 'A', 'precio' => 1])->json('producto.stock'));
        $this->assertSame(5, $this->comoAdmin()->postJson('/api/v1/productos', ['nombre' => 'B', 'precio' => 1, 'stock' => '5'])->json('producto.stock'));
        $this->comoAdmin()->postJson('/api/v1/productos', ['nombre' => 'C', 'precio' => 1, 'stock' => 'abc'])->assertStatus(400);
    }

    public function test_actualizar_cambia_campos_pero_no_permite_tocar_stock(): void
    {
        $id = $this->crear();
        $r = $this->comoAdmin()->patchJson("/api/v1/productos/$id", ['nombre' => 'Leche entera 1L', 'precio' => 1.1])->assertOk();
        $this->assertSame('Leche entera 1L', $r->json('producto.nombre'));
        $this->assertSame(1.1, $r->json('producto.precio'));
        $this->assertSame(3, $r->json('producto.stock'));

        $this->comoAdmin()->patchJson("/api/v1/productos/$id", ['stock' => 99])->assertStatus(400)
            ->assertJsonPath('error.codigo', 'VALIDACION')->assertJsonPath('error.detalles.0.campo', 'stock');
        $this->assertSame(3, Producto::find($id)->stock);
    }

    public function test_patch_distingue_campo_omitido_de_null(): void
    {
        $id = $this->crear(['latitud' => -0.18, 'longitud' => -78.47, 'precision' => 12, 'imagenUrl' => '/a.png']);

        $r = $this->comoAdmin()->patchJson("/api/v1/productos/$id", ['nombre' => 'Otro'])->assertOk();
        $this->assertSame(-0.18, $r->json('producto.latitud'));
        $this->assertSame('/a.png', $r->json('producto.imagenUrl'));

        $r = $this->comoAdmin()->patchJson("/api/v1/productos/$id", ['latitud' => null, 'imagenUrl' => null])->assertOk();
        $this->assertNull($r->json('producto.latitud'));
        $this->assertNull($r->json('producto.imagenUrl'));
        $this->assertSame(-78.47, $r->json('producto.longitud'));
        $this->assertEquals(12, $r->json('producto.precision'));
        $this->assertSame('Otro', $r->json('producto.nombre'));
    }

    #[DataProvider('patchInvalidos')]
    public function test_patch_rechaza_cuerpos_invalidos(array $cuerpo): void
    {
        $id = $this->crear();
        $this->comoAdmin()->patchJson("/api/v1/productos/$id", $cuerpo)->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
    }

    public static function patchInvalidos(): array
    {
        return [
            'clave desconocida' => [['color' => 'rojo']],
            'stock' => [['nombre' => 'X', 'stock' => 1]],
            'nombre null' => [['nombre' => null]],
            'nombre vacío' => [['nombre' => '']],
            'precio null' => [['precio' => null]],
            'precio cero' => [['precio' => 0]],
            'activo null' => [['activo' => null]],
            'activo texto' => [['activo' => 'false']],
            'activo cero' => [['activo' => 0]],
            'activo uno' => [['activo' => 1]],
            'activo arreglo' => [['activo' => [true]]],
            'latitud texto' => [['latitud' => 'norte']],
            'latitud arreglo' => [['latitud' => [1]]],
        ];
    }

    public function test_patch_con_cuerpo_vacio_es_valido_y_no_cambia_nada(): void
    {
        $id = $this->crear();
        $antes = $this->comoAdmin()->getJson("/api/v1/productos/$id")->json('producto');
        $this->comoAdmin()->patchJson("/api/v1/productos/$id", [])->assertOk()->assertJsonPath('producto', $antes);
        $this->comoAdmin()->patchJson('/api/v1/productos/99999', [])->assertNotFound()->assertJsonPath('error.mensaje', 'El producto no existe.');
    }

    public function test_patch_activo_acepta_solo_booleanos_json(): void
    {
        $id = $this->crear();
        $this->comoAdmin()->patchJson("/api/v1/productos/$id", ['activo' => false])->assertOk()->assertJsonPath('producto.activo', false);
        $this->comoAdmin()->patchJson("/api/v1/productos/$id", ['activo' => true])->assertOk()->assertJsonPath('producto.activo', true);
    }

    public function test_un_cliente_no_puede_modificar_productos(): void
    {
        $id = $this->crear();
        $this->comoCliente()->patchJson("/api/v1/productos/$id", ['nombre' => 'X'])->assertForbidden();
        $this->comoCliente()->deleteJson("/api/v1/productos/$id")->assertForbidden();
        $this->comoCliente()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => 1])->assertForbidden();
        $this->comoCliente()->postJson("/api/v1/productos/$id/conteo", ['stock' => 1])->assertForbidden();
        $this->comoCliente()->getJson("/api/v1/productos/$id/movimientos-stock")->assertForbidden();
    }

    public function test_reposicion_suma_stock_y_queda_en_el_historial(): void
    {
        $id = $this->crear();
        $r = $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => 5, 'nota' => 'Proveedor'])->assertOk();
        $this->assertSame(8, $r->json('producto.stock'));
        $mov = $this->movimientos($id)[0];
        $this->assertSame(['reposicion', 'Proveedor', 5, 8], [$mov['motivo'], $mov['referencia'], $mov['delta'], $mov['stockResultante']]);

        $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => 0])->assertStatus(400)
            ->assertJsonPath('error.detalles.0.mensaje', 'La cantidad debe ser mayor que 0.');
        foreach ([-1, 1.5, 'abc', [1], null, self::MAX_INT + 1] as $malo) {
            $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => $malo])->assertStatus(400);
        }
        $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => 1, 'nota' => str_repeat('a', 201)])->assertStatus(400);
        $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => '2'])->assertOk()->assertJsonPath('producto.stock', 10);
    }

    public function test_reposicion_que_desborda_el_entero_es_409_y_no_cambia_nada(): void
    {
        $id = $this->crear(['stock' => self::MAX_INT]);
        $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => 1])
            ->assertStatus(409)->assertJsonPath('error.codigo', 'CONFLICTO');
        $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => self::MAX_INT])->assertStatus(409);
        $this->assertSame(self::MAX_INT, Producto::find($id)->stock);
        $this->assertCount(1, $this->movimientos($id));

        $otro = $this->crear(['stock' => 1]);
        $this->comoAdmin()->postJson("/api/v1/productos/$otro/reposicion", ['cantidad' => self::MAX_INT - 1])
            ->assertOk()->assertJsonPath('producto.stock', self::MAX_INT);
    }

    public function test_salida_resta_stock_y_queda_como_ajuste_en_el_historial(): void
    {
        $id = $this->crear(['stock' => 10]);
        $reposicion = $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => 1])->assertOk();
        $r = $this->comoAdmin()->postJson("/api/v1/productos/$id/salida", ['cantidad' => 4, 'nota' => 'Producto dañado'])->assertOk();

        $this->assertSame(7, $r->json('producto.stock'));
        $this->assertSame(array_keys($reposicion->json('producto')), array_keys($r->json('producto')));
        $mov = $this->movimientos($id)[0];
        $this->assertSame(['ajuste', 'Producto dañado', -4, 7], [$mov['motivo'], $mov['referencia'], $mov['delta'], $mov['stockResultante']]);
        $this->assertNotNull($mov['usuarioId']);

        // La nota es opcional y se puede retirar todo.
        $this->comoAdmin()->postJson("/api/v1/productos/$id/salida", ['cantidad' => 7])->assertOk()->assertJsonPath('producto.stock', 0);
        $this->assertNull($this->movimientos($id)[0]['referencia']);
    }

    public function test_salida_sin_stock_suficiente_es_409_y_no_cambia_nada(): void
    {
        $id = $this->crear(['stock' => 3]);

        foreach ([4, self::MAX_INT] as $cantidad) {
            $this->comoAdmin()->postJson("/api/v1/productos/$id/salida", ['cantidad' => $cantidad])
                ->assertStatus(409)
                ->assertJsonPath('error.codigo', 'STOCK_INSUFICIENTE')
                ->assertJsonPath('error.detalles', ['productoId' => $id, 'disponible' => 3, 'solicitado' => $cantidad]);
        }
        $this->assertSame(3, Producto::find($id)->stock);
        $this->assertCount(1, $this->movimientos($id));
    }

    public function test_salida_valida_igual_que_reposicion(): void
    {
        $id = $this->crear();
        $casos = [[], ['cantidad' => 1, 'nota' => str_repeat('a', 201)], ['cantidad' => 1, 'nota' => ['x']]];
        foreach ([0, -1, 1.5, 'abc', [1], null, self::MAX_INT + 1] as $malo) {
            $casos[] = ['cantidad' => $malo];
        }

        foreach ($casos as $cuerpo) {
            $salida = $this->comoAdmin()->postJson("/api/v1/productos/$id/salida", $cuerpo)->assertStatus(400);
            $reposicion = $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", $cuerpo)->assertStatus(400);
            $this->assertSame($reposicion->json(), $salida->json());
        }
        $this->assertSame(3, Producto::find($id)->stock);
    }

    public function test_salida_exige_administrador_y_un_producto_existente(): void
    {
        $id = $this->crear();
        $this->comoCliente()->postJson("/api/v1/productos/$id/salida", ['cantidad' => 1])->assertForbidden();
        $this->comoAdmin()->postJson('/api/v1/productos/999999/salida', ['cantidad' => 1])
            ->assertNotFound()->assertJsonPath('error.codigo', 'NO_ENCONTRADO');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->postJson("/api/v1/productos/$id/salida", ['cantidad' => 1])->assertUnauthorized();
        $this->assertSame(3, Producto::find($id)->stock);
    }

    public function test_conteo_fija_el_stock_absoluto_y_registra_el_delta(): void
    {
        $id = $this->crear();
        $this->comoAdmin()->postJson("/api/v1/productos/$id/reposicion", ['cantidad' => 5]);
        $consultas = [];
        DB::listen(function ($q) use (&$consultas) {
            $consultas[] = strtolower($q->sql);
        });

        $r = $this->comoAdmin()->postJson("/api/v1/productos/$id/conteo", ['stock' => 2])->assertOk();
        $this->assertSame(2, $r->json('producto.stock'));
        $this->assertNotEmpty(array_filter($consultas, fn ($s) => str_contains($s, 'for update')), 'El conteo debe bloquear la fila.');

        $hist = $this->movimientos($id);
        $this->assertSame(['conteo', 'reposicion', 'alta'], array_column($hist, 'motivo'));
        $this->assertSame(-6, $hist[0]['delta']);
        $this->assertSame(2, $hist[0]['stockResultante']);

        $this->comoAdmin()->postJson("/api/v1/productos/$id/conteo", ['stock' => -1])->assertStatus(400)
            ->assertJsonPath('error.detalles.0.mensaje', 'El stock no puede ser negativo.');
        foreach ([1.5, 'abc', null, self::MAX_INT + 1] as $malo) {
            $this->comoAdmin()->postJson("/api/v1/productos/$id/conteo", ['stock' => $malo])->assertStatus(400);
        }
        $this->comoAdmin()->postJson("/api/v1/productos/$id/conteo", [])->assertStatus(400);
        $this->comoAdmin()->postJson("/api/v1/productos/$id/conteo", ['stock' => self::MAX_INT])->assertOk();
        $this->comoAdmin()->postJson("/api/v1/productos/$id/conteo", ['stock' => 0])->assertOk()->assertJsonPath('producto.stock', 0);
        $this->assertSame(-self::MAX_INT, $this->movimientos($id)[0]['delta']);
    }

    public function test_conteo_igual_al_stock_registra_delta_cero(): void
    {
        $id = $this->crear();
        $this->comoAdmin()->postJson("/api/v1/productos/$id/conteo", ['stock' => 3])->assertOk();
        $this->assertSame(0, $this->movimientos($id)[0]['delta']);
    }

    public function test_eliminar_es_baja_logica_el_cliente_no_lo_ve_el_admin_si(): void
    {
        $id = $this->crear();
        $this->comoAdmin()->deleteJson("/api/v1/productos/$id")->assertOk()->assertJsonPath('producto.activo', false);

        $lista = $this->comoCliente()->getJson('/api/v1/productos')->json('productos');
        $this->assertNotContains($id, array_column($lista, 'id'));
        $this->comoCliente()->getJson("/api/v1/productos/$id")->assertNotFound()->assertJsonPath('error.mensaje', 'El producto no existe.');
        $this->comoAdmin()->getJson("/api/v1/productos/$id")->assertOk();

        $this->assertNotContains($id, array_column($this->comoAdmin()->getJson('/api/v1/productos')->json('productos'), 'id'));
        $this->assertContains($id, array_column($this->comoAdmin()->getJson('/api/v1/productos?incluirInactivos=true')->json('productos'), 'id'));
        $this->assertNotContains($id, array_column($this->comoAdmin()->getJson('/api/v1/productos?incluirInactivos=false')->json('productos'), 'id'));
        // El cliente no ve inactivos aunque lo pida.
        $this->assertNotContains($id, array_column($this->comoCliente()->getJson('/api/v1/productos?incluirInactivos=true')->json('productos'), 'id'));
    }

    #[DataProvider('listadosInvalidos')]
    public function test_incluir_inactivos_invalido_es_400(string $consulta): void
    {
        $this->comoAdmin()->getJson("/api/v1/productos?$consulta")->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
    }

    public static function listadosInvalidos(): array
    {
        return [
            'uno' => ['incluirInactivos=1'],
            'mayúscula' => ['incluirInactivos=TRUE'],
            'vacío' => ['incluirInactivos='],
            'arreglo' => ['incluirInactivos[]=true'],
        ];
    }

    public function test_producto_inexistente_devuelve_404(): void
    {
        $this->comoAdmin()->postJson('/api/v1/productos/9999/reposicion', ['cantidad' => 1])
            ->assertNotFound()->assertJsonPath('error.mensaje', 'El producto 9999 no existe.');
        $this->comoAdmin()->postJson('/api/v1/productos/9999/conteo', ['stock' => 1])
            ->assertNotFound()->assertJsonPath('error.mensaje', 'El producto no existe.');
        $this->comoAdmin()->deleteJson('/api/v1/productos/9999')->assertNotFound();
        $this->comoAdmin()->getJson('/api/v1/productos/9999/movimientos-stock')->assertNotFound();
        $this->comoCliente()->getJson('/api/v1/productos/9999')->assertNotFound();
    }

    public function test_id_no_numerico_es_ruta_no_encontrada(): void
    {
        foreach (['abc', '1.5', '99999999999'] as $id) {
            $this->comoAdmin()->getJson("/api/v1/productos/$id")->assertNotFound()->assertJsonPath('error.codigo', 'RUTA_NO_ENCONTRADA');
        }
    }

    public function test_historial_ordena_por_fecha_e_id_descendentes(): void
    {
        $id = $this->crear();
        $base = MovimientoStock::where('producto_id', $id)->first()->creado_en;
        foreach ([1, 2, 3] as $n) {
            MovimientoStock::create([
                'producto_id' => $id, 'delta' => $n, 'stock_resultante' => $n, 'motivo' => 'ajuste', 'creado_en' => $base,
            ]);
        }
        $this->assertSame([3, 2, 1, 3], array_column($this->movimientos($id), 'delta'));
    }

    // --- StockServicio ---

    public function test_aplicar_delta_actualiza_en_una_sola_sentencia_y_registra_el_movimiento(): void
    {
        $id = $this->crear(['stock' => 4]);
        $consultas = [];
        DB::listen(function ($q) use (&$consultas) {
            $consultas[] = strtolower($q->sql);
        });

        $producto = DB::transaction(fn () => app(StockServicio::class)->aplicarDelta($id, -3, 'reserva', 'reserva 12', null));

        $this->assertSame(1, $producto->stock);
        $this->assertSame('Leche 1L', $producto->nombre);
        $this->assertSame(1.05, $producto->precio);
        $this->assertEmpty(
            array_filter($consultas, fn ($s) => str_starts_with($s, 'select') && str_contains($s, 'productos')),
            'No debe leer antes de escribir.',
        );
        $mov = MovimientoStock::where('producto_id', $id)->orderByDesc('id')->first();
        $this->assertSame([-3, 1, 'reserva', 'reserva 12', null], [$mov->delta, $mov->stock_resultante, $mov->motivo, $mov->referencia, $mov->usuario_id]);
    }

    public function test_aplicar_delta_sin_stock_suficiente_es_409_con_detalles(): void
    {
        $id = $this->crear(['stock' => 3, 'nombre' => 'Papas']);
        try {
            DB::transaction(fn () => app(StockServicio::class)->aplicarDelta($id, -99, 'reserva', null, null));
            $this->fail('Debía fallar.');
        } catch (ErrorApp $e) {
            $this->assertSame([409, 'STOCK_INSUFICIENTE', 'No hay stock suficiente de "Papas".'], [$e->estado, $e->codigo, $e->getMessage()]);
            $this->assertSame(['productoId' => $id, 'disponible' => 3, 'solicitado' => 99], $e->detalles);
        }
        $this->assertSame(3, Producto::find($id)->stock);
        $this->assertCount(1, $this->movimientos($id));
    }

    public function test_aplicar_delta_exigiendo_activo(): void
    {
        $id = $this->crear(['nombre' => 'Papas']);
        $this->comoAdmin()->deleteJson("/api/v1/productos/$id");
        $servicio = app(StockServicio::class);

        try {
            DB::transaction(fn () => $servicio->aplicarDelta($id, -1, 'reserva', null, null, true));
            $this->fail('Debía fallar.');
        } catch (ErrorApp $e) {
            $this->assertSame([409, 'PRODUCTO_NO_DISPONIBLE', 'El producto "Papas" no está disponible.'], [$e->estado, $e->codigo, $e->getMessage()]);
            $this->assertSame(['productoId' => $id], $e->detalles);
        }
        // Sin exigir activo, un inactivo se puede ajustar (devolver stock al cancelar).
        $this->assertSame(4, DB::transaction(fn () => $servicio->aplicarDelta($id, 1, 'cancelacion', null, null))->stock);
    }

    public function test_aplicar_delta_de_producto_inexistente_es_404(): void
    {
        try {
            DB::transaction(fn () => app(StockServicio::class)->aplicarDelta(424242, 1, 'ajuste', null, null));
            $this->fail('Debía fallar.');
        } catch (ErrorApp $e) {
            $this->assertSame([404, 'El producto 424242 no existe.'], [$e->estado, $e->getMessage()]);
        }
    }

    public function test_aplicar_delta_no_desborda_el_entero(): void
    {
        $id = $this->crear(['stock' => self::MAX_INT - 1]);
        $servicio = app(StockServicio::class);
        try {
            DB::transaction(fn () => $servicio->aplicarDelta($id, 2, 'ajuste', null, null));
            $this->fail('Debía fallar.');
        } catch (ErrorApp $e) {
            $this->assertSame([409, 'CONFLICTO'], [$e->estado, $e->codigo]);
        }
        $this->assertSame(self::MAX_INT, DB::transaction(fn () => $servicio->aplicarDelta($id, 1, 'ajuste', null, null))->stock);
        try {
            DB::transaction(fn () => $servicio->aplicarDelta($id, PHP_INT_MAX, 'ajuste', null, null));
            $this->fail('Debía fallar.');
        } catch (ErrorApp $e) {
            $this->assertSame(409, $e->estado);
        }
        try {
            DB::transaction(fn () => $servicio->aplicarDelta($id, PHP_INT_MIN, 'ajuste', null, null));
            $this->fail('Debía fallar.');
        } catch (ErrorApp $e) {
            $this->assertSame('STOCK_INSUFICIENTE', $e->codigo);
        }
    }

    // --- imagen ---

    public function test_el_admin_sube_una_imagen_publica_descargable_sin_token(): void
    {
        $bytes = self::PNG.'contenido';
        $r = $this->comoAdmin()->subirImagen(1, $this->subido($bytes))->assertOk();
        $url = $r->json('producto.imagenUrl');
        $this->assertMatchesRegularExpression('#^/api/v1/archivos/\d+$#', $url);
        $this->assertSame(1, $r->json('producto.id'));

        $descarga = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($bytes, $descarga->baseResponse->getContent());
        $this->assertTrue(Archivo::find((int) basename($url))->publico);
    }

    public function test_rechaza_pdf_y_contenido_falso_como_imagen(): void
    {
        $this->comoAdmin()->subirImagen(1, $this->subido('%PDF-1.4', 'a.pdf', 'application/pdf'))
            ->assertStatus(400)->assertJsonPath('error.codigo', 'TIPO_ARCHIVO_NO_PERMITIDO');
        $this->comoAdmin()->subirImagen(1, $this->subido('no soy png'))->assertStatus(400)
            ->assertJsonPath('error.codigo', 'TIPO_ARCHIVO_NO_PERMITIDO');
        $this->comoAdmin()->subirImagen(1, null)->assertStatus(400)->assertJsonPath('error.codigo', 'ARCHIVO_REQUERIDO');
        $this->assertSame(0, Archivo::count());
        $this->assertNull(Producto::find(1)->imagen_url);
    }

    public function test_rechaza_archivos_de_mas_de_5_mb(): void
    {
        $this->comoAdmin()->subirImagen(1, $this->subido(self::PNG.str_repeat("\0", 5 * 1024 * 1024)))
            ->assertStatus(413)->assertJsonPath('error.codigo', 'ARCHIVO_DEMASIADO_GRANDE');
        $this->assertSame(0, Archivo::count());
    }

    public function test_producto_inexistente_no_deja_archivo_huerfano(): void
    {
        $this->comoAdmin()->subirImagen(9999, $this->subido(self::PNG.'x'))
            ->assertNotFound()->assertJsonPath('error.mensaje', 'El producto no existe.');
        $this->assertSame(0, Archivo::count());
    }

    public function test_cliente_recibe_403_antes_de_validar_el_archivo(): void
    {
        $this->comoCliente()->subirImagen(1, $this->subido('%PDF-1.4', 'a.pdf', 'application/pdf'))
            ->assertForbidden()->assertJsonPath('error.codigo', 'PROHIBIDO');
        $this->comoCliente()->subirImagen(9999, null)->assertForbidden();
        $this->flushHeaders();
        Auth::forgetGuards();
        $this->subirImagen(1, $this->subido(self::PNG))->assertUnauthorized();
        $this->assertSame(0, Archivo::count());
    }

    public function test_el_admin_puede_poner_imagen_a_un_producto_inactivo(): void
    {
        $id = $this->crear();
        $this->comoAdmin()->deleteJson("/api/v1/productos/$id");
        $r = $this->comoAdmin()->subirImagen($id, $this->subido(self::PNG.'x'))->assertOk();
        $this->assertSame(1, Archivo::count());
        $this->assertSame('/api/v1/archivos/'.Archivo::first()->id, $r->json('producto.imagenUrl'));
    }
}
