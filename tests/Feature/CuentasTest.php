<?php

namespace Tests\Feature;

use App\Exceptions\ErrorApp;
use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\Usuario;
use App\Services\CuentasServicio;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CuentasTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENTES = '/api/v1/clientes';

    private function servicio(): CuentasServicio
    {
        return $this->app->make(CuentasServicio::class);
    }

    private function mostrador(array $datos = []): int
    {
        return $this->comoAdmin()->postJson(self::CLIENTES, $datos + ['nombre' => 'Doña Rosa', 'telefono' => '0987777777'])
            ->assertCreated()->json('cliente.id');
    }

    private function cargo(int $id, float $monto): void
    {
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/cargos", ['monto' => $monto])->assertCreated();
    }

    // --- cuentas de clientes (administrador) ---

    public function test_cargo_directo_ajuste_con_signo_y_detalle_con_historial(): void
    {
        $id = $this->mostrador(['limiteCredito' => 30]);
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/cargos", ['monto' => 4, 'descripcion' => 'Pan y leche'])
            ->assertCreated()
            ->assertJsonPath('movimiento.tipo', 'cargo')
            ->assertJsonPath('movimiento.origen', 'manual')
            ->assertJsonPath('movimiento.descripcion', 'Pan y leche');
        // falta la descripción
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/ajustes", ['monto' => -1.5])->assertStatus(400);
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/ajustes", ['monto' => -1.5, 'descripcion' => 'Error de cobro'])
            ->assertCreated();

        $det = $this->comoAdmin()->getJson(self::CLIENTES."/$id")->assertOk();
        $this->assertSame('Doña Rosa', $det->json('cliente.nombre'));
        $this->assertSame(2.5, $det->json('cliente.deuda'));
        $this->assertEquals(30, $det->json('cliente.limiteCredito'));
        $this->assertFalse($det->json('cliente.tieneCuenta'));
        $this->assertEquals([['ajuste', -1.5], ['cargo', 4]], array_map(
            fn ($m) => [$m['tipo'], $m['efecto']],
            $det->json('cliente.movimientos'),
        ));

        $lista = $this->comoAdmin()->getJson(self::CLIENTES.'?busqueda=rosa')->assertOk();
        $this->assertCount(1, $lista->json('clientes'));
        $this->assertSame(2.5, $lista->json('clientes.0.deuda'));
    }

    public function test_telefono_repetido_de_mostrador_devuelve_409(): void
    {
        $this->mostrador();

        $this->comoAdmin()->postJson(self::CLIENTES, ['nombre' => 'Otra Rosa', 'telefono' => '098-777-7777'])
            ->assertStatus(409)
            ->assertJsonPath('error.codigo', 'TELEFONO_EN_USO')
            ->assertJsonPath('error.mensaje', 'Ya existe un cliente con ese teléfono.');
        $this->assertSame(1, Cliente::count());
    }

    public function test_el_libro_de_movimientos_no_admite_update_ni_delete(): void
    {
        $this->cargo($this->mostrador(), 1);

        foreach (['UPDATE movimientos SET monto = 1', 'DELETE FROM movimientos'] as $sql) {
            try {
                // Transacción propia (savepoint): el error no aborta la de la prueba.
                DB::transaction(fn () => DB::statement($sql));
                $this->fail("Debió rechazar: $sql");
            } catch (QueryException $e) {
                $this->assertStringContainsString('no admite', $e->getMessage());
            }
        }
        $this->assertSame(1, Movimiento::count());
    }

    // --- forma de las respuestas ---

    public function test_forma_del_cliente_y_del_movimiento(): void
    {
        $id = $this->mostrador();
        $m = $this->comoAdmin()->postJson(self::CLIENTES."/$id/cargos", ['monto' => 4.5])->assertCreated()->json('movimiento');

        $this->assertSame(
            ['id', 'clienteId', 'tipo', 'monto', 'efecto', 'origen', 'referencia', 'descripcion', 'creadoPor', 'creadoEn'],
            array_keys($m),
        );
        $this->assertSame(4.5, $m['monto']);
        $this->assertSame(4.5, $m['efecto']);
        $this->assertSame('Cargo directo en mostrador', $m['descripcion']);
        $this->assertNull($m['referencia']);
        $this->assertIsInt($m['creadoPor']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $m['creadoEn']);

        $c = $this->comoAdmin()->getJson(self::CLIENTES."/$id")->json('cliente');
        $this->assertSame(
            ['id', 'nombre', 'telefono', 'correo', 'tieneCuenta', 'usuarioId', 'limitePersonalizado', 'limiteCredito', 'deuda', 'creadoEn', 'movimientos'],
            array_keys($c),
        );
        $this->assertNull($c['limitePersonalizado']);
        $this->assertEquals(50, $c['limiteCredito']);
    }

    public function test_el_pago_tiene_efecto_negativo(): void
    {
        $id = $this->mostrador();
        $this->cargo($id, 10);
        $this->servicio()->anotar($id, 'pago', 4.0, 'comprobante', '7', null, null);

        $det = $this->comoAdmin()->getJson(self::CLIENTES."/$id")->json('cliente');
        $this->assertEquals(6, $det['deuda']);
        $this->assertEquals(['pago', 4, -4, '7'], [
            $det['movimientos'][0]['tipo'], $det['movimientos'][0]['monto'], $det['movimientos'][0]['efecto'], $det['movimientos'][0]['referencia'],
        ]);
    }

    public function test_el_detalle_de_un_cliente_con_cuenta_incluye_correo_y_usuario(): void
    {
        $cliente = Cliente::factory()->create();
        $this->comoCliente($cliente);

        $c = $this->comoAdmin()->getJson(self::CLIENTES."/$cliente->id")->json('cliente');
        $this->assertTrue($c['tieneCuenta']);
        $this->assertSame($cliente->fresh()->usuario_id, $c['usuarioId']);
        $this->assertSame(Usuario::find($c['usuarioId'])->correo, $c['correo']);
    }

    // --- sumas exactas ---

    public function test_la_deuda_se_suma_sin_error_de_coma_flotante(): void
    {
        $id = $this->mostrador();
        $this->cargo($id, 0.1);
        $this->cargo($id, 0.2);

        $this->assertSame(0.3, $this->comoAdmin()->getJson(self::CLIENTES."/$id")->json('cliente.deuda'));
        $this->assertSame(0.3, $this->servicio()->deuda($id));
    }

    public function test_la_deuda_es_la_misma_en_todas_las_vistas_con_cargo_pago_y_ajustes(): void
    {
        $cliente = Cliente::factory()->create(['nombre' => 'Rosa']);
        $id = $cliente->id;
        $this->cargo($id, 10.1);
        $this->servicio()->anotar($id, 'pago', 3.55, 'entrega', '1', null, null);
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/ajustes", ['monto' => 2.2, 'descripcion' => 'Falta cobrar'])->assertCreated();
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/ajustes", ['monto' => -1.35, 'descripcion' => 'Error de cobro'])->assertCreated();
        // El resto de los clientes no influye.
        $this->cargo(Cliente::factory()->create()->id, 99);

        $lista = collect($this->comoAdmin()->getJson(self::CLIENTES)->assertOk()->json('clientes'))->firstWhere('id', $id);
        $detalle = $this->comoAdmin()->getJson(self::CLIENTES."/$id")->assertOk()->json('cliente');
        $cuenta = $this->comoCliente($cliente)->getJson('/api/v1/cuenta')->assertOk();
        $suma = array_sum(array_map(fn ($m) => (int) round($m['efecto'] * 100), $detalle['movimientos'])) / 100;

        $this->assertSame(7.4, $lista['deuda']);
        $this->assertSame(7.4, $detalle['deuda']);
        $this->assertSame(7.4, $cuenta->json('deuda'));
        $this->assertSame(7.4, $cuenta->json('cliente.deuda'));
        $this->assertSame(7.4, $this->servicio()->deuda($id));
        $this->assertSame(7.4, $suma);
        $this->assertCount(4, $detalle['movimientos']);
    }

    public function test_el_monto_se_redondea_a_2_decimales_antes_de_validar(): void
    {
        $id = $this->mostrador();

        $this->comoAdmin()->postJson(self::CLIENTES."/$id/cargos", ['monto' => 0.004])->assertStatus(400);
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/ajustes", ['monto' => 0.004, 'descripcion' => 'redondea a cero'])->assertStatus(400);
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/cargos", ['monto' => 1.239])
            ->assertCreated()->assertJsonPath('movimiento.monto', 1.24);
    }

    public function test_el_monto_maximo_cabe_y_uno_mayor_devuelve_400(): void
    {
        $id = $this->mostrador();

        $this->comoAdmin()->postJson(self::CLIENTES."/$id/cargos", ['monto' => 9999999999.01])->assertStatus(400);
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/cargos", ['monto' => 9999999999])->assertCreated();
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/ajustes", ['monto' => -9999999999, 'descripcion' => 'compensa'])->assertCreated();
        $this->comoAdmin()->postJson(self::CLIENTES."/$id/ajustes", ['monto' => -10000000000, 'descripcion' => 'demasiado'])->assertStatus(400);
        $this->assertSame(0.0, $this->servicio()->deuda($id));
    }

    // --- límite de crédito ---

    public function test_limite_personalizado_y_vuelta_al_defecto(): void
    {
        $id = $this->mostrador();
        $this->cargo($id, 12);

        $r = $this->comoAdmin()->patchJson(self::CLIENTES."/$id/limite-credito", ['limiteCredito' => 20])->assertOk();
        $this->assertEquals(20, $r->json('cliente.limiteCredito'));
        $this->assertEquals(20, $r->json('cliente.limitePersonalizado'));
        $this->assertEquals(12, $r->json('cliente.deuda'));

        $r = $this->comoAdmin()->patchJson(self::CLIENTES."/$id/limite-credito", ['limiteCredito' => null])->assertOk();
        $this->assertEquals(50, $r->json('cliente.limiteCredito'));
        $this->assertNull($r->json('cliente.limitePersonalizado'));
    }

    public function test_limite_null_vuelve_al_defecto(): void
    {
        $cliente = Cliente::factory()->create(['limite_credito' => 80]);
        $this->assertSame(80.0, $this->servicio()->limiteDe($cliente));

        $cliente->update(['limite_credito' => null]);
        $this->assertSame(50.0, $this->servicio()->limiteDe($cliente->fresh()));

        config(['manodura.limite_credito_defecto' => 10.0]);
        $this->assertSame(10.0, $this->servicio()->limiteDe($cliente->fresh()));
    }

    public function test_deuda_igual_al_limite_esta_permitida(): void
    {
        $cliente = Cliente::factory()->create(['limite_credito' => 10]);
        $this->servicio()->anotar($cliente->id, 'cargo', 10.0, 'manual', null, null, null);

        $this->servicio()->verificarLimite($cliente->id);
        $this->addToAssertionCount(1);
    }

    public function test_deuda_mayor_al_limite_lanza_409(): void
    {
        $cliente = Cliente::factory()->create(['limite_credito' => 10]);
        $this->servicio()->anotar($cliente->id, 'cargo', 10.01, 'manual', null, null, null);

        try {
            $this->servicio()->verificarLimite($cliente->id);
            $this->fail('Debió lanzar LIMITE_CREDITO_SUPERADO.');
        } catch (ErrorApp $e) {
            $this->assertSame(409, $e->estado);
            $this->assertSame('LIMITE_CREDITO_SUPERADO', $e->codigo);
            $this->assertSame('Tu deuda supera el límite de crédito. Paga para volver a reservar.', $e->getMessage());
            $this->assertSame(['deuda' => 10.01, 'limiteCredito' => 10.0], $e->detalles);
        }
    }

    public function test_el_limite_se_compara_en_centavos(): void
    {
        $cliente = Cliente::factory()->create(['limite_credito' => 0.3]);
        $this->servicio()->anotar($cliente->id, 'cargo', 0.1, 'manual', null, null, null);
        $this->servicio()->anotar($cliente->id, 'cargo', 0.2, 'manual', null, null, null);

        // 0.1 + 0.2 en coma flotante supera 0.3; en centavos son iguales.
        $this->servicio()->verificarLimite($cliente->id);
        $this->addToAssertionCount(1);
    }

    public function test_verificar_limite_de_un_cliente_inexistente_devuelve_404(): void
    {
        $this->expectExceptionObject(ErrorApp::noEncontrado('El cliente no existe.'));
        $this->servicio()->verificarLimite(999999);
    }

    // --- uso dentro de transacciones de otros servicios ---

    public function test_anotar_y_verificar_funcionan_anidados_y_no_tragan_errores(): void
    {
        $cliente = Cliente::factory()->create(['limite_credito' => 5]);

        try {
            DB::transaction(function () use ($cliente) {
                $this->servicio()->anotar($cliente->id, 'cargo', 6.0, 'reserva', '1', null, null);
                $this->servicio()->verificarLimite($cliente->id);
            });
            $this->fail('El error debía salir de la transacción.');
        } catch (ErrorApp $e) {
            $this->assertSame('LIMITE_CREDITO_SUPERADO', $e->codigo);
        }

        // La transacción externa se deshizo con el cargo incluido.
        $this->assertSame(0, Movimiento::count());
    }

    public function test_anotar_en_cliente_inexistente_devuelve_404_y_no_deja_filas(): void
    {
        try {
            $this->servicio()->anotar(999999, 'cargo', 1.0, 'manual', null, null, null);
            $this->fail('Debió lanzar 404.');
        } catch (ErrorApp $e) {
            $this->assertSame(404, $e->estado);
        }
        $this->assertSame(0, Movimiento::count());
    }

    // --- listado ---

    public function test_el_listado_calcula_la_deuda_sin_una_consulta_por_cliente(): void
    {
        $contar = function (): int {
            $admin = $this->comoAdmin();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $admin->getJson(self::CLIENTES)->assertOk();

            return count(DB::getQueryLog());
        };

        $this->mostrador(['nombre' => 'Uno', 'telefono' => '0990000001']);
        $con1 = $contar();

        foreach ([2, 3, 4, 5] as $n) {
            $id = $this->mostrador(['nombre' => "Cliente $n", 'telefono' => "099000000$n"]);
            $this->cargo($id, $n);
        }
        $this->assertSame($con1, $contar());
    }

    public function test_el_listado_va_ordenado_por_nombre_y_trae_la_deuda(): void
    {
        $b = $this->mostrador(['nombre' => 'Beto', 'telefono' => '0990000002']);
        $a = $this->mostrador(['nombre' => 'Ana', 'telefono' => '0990000001']);
        $this->cargo($b, 3);

        $lista = $this->comoAdmin()->getJson(self::CLIENTES)->assertOk()->json('clientes');
        $this->assertSame([$a, $b], array_column($lista, 'id'));
        $this->assertEquals([0, 3], array_column($lista, 'deuda'));
    }

    public function test_busqueda_por_nombre_sin_distinguir_mayusculas_y_por_telefono(): void
    {
        $this->mostrador(['nombre' => 'Ana María', 'telefono' => '0991112222']);
        $this->mostrador(['nombre' => 'Luis', 'telefono' => '0993334444']);

        $ids = fn (string $q) => array_column(
            $this->comoAdmin()->getJson(self::CLIENTES.'?busqueda='.urlencode($q))->assertOk()->json('clientes'),
            'nombre',
        );
        $this->assertSame(['Ana María'], $ids('ANA'));
        $this->assertSame(['Luis'], $ids('3334'));
        $this->assertSame([], $ids('zzz'));
        $this->assertCount(2, $ids(''));
    }

    #[DataProvider('busquedasConComodines')]
    public function test_busqueda_con_comodines_nunca_da_error(string $q, int $esperados): void
    {
        $this->mostrador(['nombre' => 'Ana', 'telefono' => '0991112222']);
        $this->mostrador(['nombre' => 'Luis', 'telefono' => '0993334444']);

        $this->assertCount($esperados, $this->comoAdmin()->getJson(self::CLIENTES.'?busqueda='.urlencode($q))->assertOk()->json('clientes'));
    }

    public static function busquedasConComodines(): array
    {
        // Igual que en Node, % y _ siguen siendo comodines de LIKE.
        return [
            'porcentaje' => ['%', 2],
            'guion bajo' => ['_', 2],
            'barra final' => ['\\', 0],
            'barra triple' => ['a\\\\\\', 0],
            'barra escapa comodin' => ['\\%', 0],
        ];
    }

    #[DataProvider('busquedasInvalidas')]
    public function test_busqueda_invalida_devuelve_400(string $consulta): void
    {
        $this->comoAdmin()->getJson(self::CLIENTES.'?'.$consulta)
            ->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
    }

    public static function busquedasInvalidas(): array
    {
        return [
            'arreglo' => ['busqueda[]=a'],
            'mapa' => ['busqueda[x]=a'],
            'muy larga' => ['busqueda='.str_repeat('a', 101)],
            'utf8 inválido' => ['busqueda=%FF%FE'],
        ];
    }

    // --- validación ---

    #[DataProvider('mostradoresInvalidos')]
    public function test_crear_mostrador_con_datos_invalidos_devuelve_400(array $datos, string $campo): void
    {
        $r = $this->comoAdmin()->postJson(self::CLIENTES, $datos)->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
        $this->assertContains($campo, array_column($r->json('error.detalles'), 'campo'));
        $this->assertSame(0, Cliente::count());
    }

    public static function mostradoresInvalidos(): array
    {
        $ok = ['nombre' => 'Don Pepe', 'telefono' => '0995551234'];

        return [
            'sin nombre' => [['telefono' => '0995551234'], 'nombre'],
            'nombre corto' => [['nombre' => 'A'] + $ok, 'nombre'],
            'nombre largo' => [['nombre' => str_repeat('a', 121)] + $ok, 'nombre'],
            'nombre arreglo' => [['nombre' => ['x']] + $ok, 'nombre'],
            'sin teléfono' => [['nombre' => 'Pepe'], 'telefono'],
            'teléfono corto' => [['telefono' => '12345'] + $ok, 'telefono'],
            'teléfono largo' => [['telefono' => '1234567890123456'] + $ok, 'telefono'],
            'teléfono número' => [['telefono' => 995551234] + $ok, 'telefono'],
            'límite negativo' => [['limiteCredito' => -1] + $ok, 'limiteCredito'],
            'límite enorme' => [['limiteCredito' => 10000000000] + $ok, 'limiteCredito'],
            'límite texto' => [['limiteCredito' => 'mucho'] + $ok, 'limiteCredito'],
            'límite arreglo' => [['limiteCredito' => [1]] + $ok, 'limiteCredito'],
        ];
    }

    public function test_crear_mostrador_normaliza_el_telefono_y_acepta_limite_nulo_o_con_decimales(): void
    {
        $r = $this->comoAdmin()->postJson(self::CLIENTES, ['nombre' => '  Don Pepe ', 'telefono' => '099 555-1234', 'limiteCredito' => 30.456])
            ->assertCreated();
        $this->assertSame('Don Pepe', $r->json('cliente.nombre'));
        $this->assertSame('0995551234', $r->json('cliente.telefono'));
        $this->assertSame(30.46, $r->json('cliente.limitePersonalizado'));
        $this->assertEquals(0, $r->json('cliente.deuda'));
        $this->assertFalse($r->json('cliente.tieneCuenta'));
        $this->assertNull($r->json('cliente.correo'));
        $this->assertNull($r->json('cliente.usuarioId'));

        $r = $this->comoAdmin()->postJson(self::CLIENTES, ['nombre' => 'Otro', 'telefono' => '0995559999', 'limiteCredito' => null])->assertCreated();
        $this->assertNull($r->json('cliente.limitePersonalizado'));
        $this->assertEquals(50, $r->json('cliente.limiteCredito'));
    }

    #[DataProvider('limitesInvalidos')]
    public function test_limite_de_credito_invalido_devuelve_400(array $cuerpo): void
    {
        $id = $this->mostrador();

        $this->comoAdmin()->patchJson(self::CLIENTES."/$id/limite-credito", $cuerpo)
            ->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
    }

    public static function limitesInvalidos(): array
    {
        return [
            'ausente' => [[]],
            'negativo' => [['limiteCredito' => -0.01]],
            'enorme' => [['limiteCredito' => 9999999999.01]],
            'texto' => [['limiteCredito' => 'x']],
            'arreglo' => [['limiteCredito' => []]],
            'booleano' => [['limiteCredito' => true]],
        ];
    }

    #[DataProvider('cargosInvalidos')]
    public function test_cargo_y_ajuste_invalidos_devuelven_400(string $ruta, array $cuerpo): void
    {
        $id = $this->mostrador();

        $this->comoAdmin()->postJson(self::CLIENTES."/$id/$ruta", $cuerpo)
            ->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
        $this->assertSame(0, Movimiento::count());
    }

    public static function cargosInvalidos(): array
    {
        return [
            'cargo sin monto' => ['cargos', []],
            'cargo cero' => ['cargos', ['monto' => 0]],
            'cargo negativo' => ['cargos', ['monto' => -1]],
            'cargo texto' => ['cargos', ['monto' => 'x']],
            'cargo arreglo' => ['cargos', ['monto' => [1]]],
            'cargo nulo' => ['cargos', ['monto' => null]],
            'cargo descripción larga' => ['cargos', ['monto' => 1, 'descripcion' => str_repeat('a', 301)]],
            'cargo descripción arreglo' => ['cargos', ['monto' => 1, 'descripcion' => ['x']]],
            'ajuste cero' => ['ajustes', ['monto' => 0, 'descripcion' => 'nada']],
            'ajuste sin monto' => ['ajustes', ['descripcion' => 'nada']],
            'ajuste sin descripción' => ['ajustes', ['monto' => 1]],
            'ajuste descripción corta' => ['ajustes', ['monto' => 1, 'descripcion' => 'ab']],
            'ajuste descripción larga' => ['ajustes', ['monto' => 1, 'descripcion' => str_repeat('a', 301)]],
            'ajuste texto' => ['ajustes', ['monto' => 'x', 'descripcion' => 'abc']],
        ];
    }

    public function test_el_cargo_acepta_un_monto_numerico_en_texto(): void
    {
        $id = $this->mostrador();

        $this->comoAdmin()->postJson(self::CLIENTES."/$id/cargos", ['monto' => '4.5'])
            ->assertCreated()->assertJsonPath('movimiento.monto', 4.5);
    }

    // --- 404 y permisos ---

    public function test_cliente_inexistente_devuelve_404_en_todas_las_rutas_con_id(): void
    {
        $this->comoAdmin()->getJson(self::CLIENTES.'/999999')->assertNotFound()->assertJsonPath('error.mensaje', 'El cliente no existe.');
        $this->comoAdmin()->patchJson(self::CLIENTES.'/999999/limite-credito', ['limiteCredito' => 1])->assertNotFound();
        $this->comoAdmin()->postJson(self::CLIENTES.'/999999/cargos', ['monto' => 1])->assertNotFound();
        $this->comoAdmin()->postJson(self::CLIENTES.'/999999/ajustes', ['monto' => 1, 'descripcion' => 'abc'])->assertNotFound();
        $this->assertSame(0, Movimiento::count());
    }

    public function test_id_no_numerico_o_fuera_de_rango_devuelve_404_ruta_no_encontrada(): void
    {
        foreach (['abc', '0x1', '1.5', '2147483648', '99999999999999999999'] as $id) {
            $this->comoAdmin()->getJson(self::CLIENTES."/$id")
                ->assertNotFound()->assertJsonPath('error.codigo', 'RUTA_NO_ENCONTRADA');
        }
    }

    public function test_solo_el_administrador_gestiona_clientes(): void
    {
        $id = $this->mostrador();
        $rutas = [
            ['getJson', ''], ['postJson', ''], ['getJson', "/$id"], ['patchJson', "/$id/limite-credito"],
            ['postJson', "/$id/cargos"], ['postJson', "/$id/ajustes"],
        ];

        foreach ($rutas as [$metodo, $sufijo]) {
            // Sin token: se olvida el de la petición anterior.
            Auth::forgetGuards();
            $this->flushHeaders()->{$metodo}(self::CLIENTES.$sufijo, [])->assertUnauthorized();
            $this->comoCliente()->{$metodo}(self::CLIENTES.$sufijo, [])->assertForbidden();
        }
    }

    // --- GET /cuenta ---

    public function test_cuenta_del_cliente_con_forma_y_orden_del_contrato(): void
    {
        $cliente = Cliente::factory()->create(['limite_credito' => 20]);
        $this->servicio()->anotar($cliente->id, 'cargo', 6.3, 'reserva', '9', 'Reserva #9', null);
        $this->servicio()->anotar($cliente->id, 'pago', 1.3, 'entrega', '9', null, null);

        $r = $this->comoCliente($cliente)->getJson('/api/v1/cuenta')->assertOk();

        $this->assertSame(['cliente', 'deuda', 'limiteCredito', 'movimientos'], array_keys($r->json()));
        $this->assertEquals(5, $r->json('deuda'));
        $this->assertEquals(20, $r->json('limiteCredito'));
        $this->assertSame($cliente->id, $r->json('cliente.id'));
        $this->assertEquals(5, $r->json('cliente.deuda'));
        $this->assertSame($cliente->fresh()->usuario->correo, $r->json('cliente.correo'));
        $this->assertTrue($r->json('cliente.tieneCuenta'));
        $this->assertSame(['pago', 'cargo'], array_column($r->json('movimientos'), 'tipo'));
        $this->assertSame([-1.3, 6.3], array_column($r->json('movimientos'), 'efecto'));
    }

    public function test_cuenta_solo_muestra_los_movimientos_propios(): void
    {
        $otro = Cliente::factory()->create();
        $this->servicio()->anotar($otro->id, 'cargo', 9.0, 'manual', null, null, null);

        $r = $this->comoCliente()->getJson('/api/v1/cuenta')->assertOk();
        $this->assertEquals(0, $r->json('deuda'));
        $this->assertSame([], $r->json('movimientos'));
    }

    public function test_cuenta_exige_rol_cliente(): void
    {
        $this->getJson('/api/v1/cuenta')->assertUnauthorized();
        $this->comoAdmin()->getJson('/api/v1/cuenta')->assertForbidden();
    }

    public function test_cuenta_de_un_usuario_cliente_sin_cliente_asociado_devuelve_404(): void
    {
        $usuario = Usuario::factory()->create();
        $this->withToken($usuario->createToken('app')->plainTextToken);

        $this->getJson('/api/v1/cuenta')
            ->assertNotFound()
            ->assertJsonPath('error.codigo', 'NO_ENCONTRADO')
            ->assertJsonPath('error.mensaje', 'Tu usuario no tiene un cliente asociado.');
    }
}
