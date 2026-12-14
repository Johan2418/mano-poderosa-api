<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\MovimientoStock;
use App\Models\Pago;
use App\Models\Producto;
use App\Models\PushToken;
use App\Models\Reserva;
use App\Models\Usuario;
use App\Services\AvisosServicio;
use App\Services\ProductosServicio;
use App\Support\Fecha;
use App\Support\ReglasReserva;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'clave-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        config(['manodura.demo_clave' => self::CLAVE]);
    }

    private function sembrar(): void
    {
        $this->seed(DemoSeeder::class);
    }

    private function errorAlSembrar(): string
    {
        try {
            $this->sembrar();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        $this->fail('Se esperaba que el sembrado fallara.');
    }

    /** @return array<string, int> */
    private function conteos(): array
    {
        $tablas = ['usuarios', 'clientes', 'productos', 'reservas', 'reserva_items', 'movimientos', 'movimientos_stock', 'pagos', 'archivos'];

        return array_combine($tablas, array_map(fn ($tabla) => DB::table($tabla)->count(), $tablas));
    }

    public static function clavesNoValidas(): array
    {
        return ['ausente' => [null], 'vacía' => [''], 'corta' => ['siete77'], 'espacios' => ['          ']];
    }

    #[DataProvider('clavesNoValidas')]
    public function test_sin_una_clave_de_8_caracteres_falla_y_no_crea_nada(?string $clave): void
    {
        config(['manodura.demo_clave' => $clave]);

        $mensaje = $this->errorAlSembrar();

        $this->assertStringContainsString('DEMO_CLAVE', $mensaje);
        $this->assertStringContainsString('8 caracteres', $mensaje);
        $this->assertStringNotContainsString('siete77', $mensaje);
        $this->assertSame(0, array_sum($this->conteos()));
    }

    public function test_crea_un_catalogo_con_codigos_internos_validos_e_imagen(): void
    {
        $this->sembrar();

        $productos = Producto::all();
        $this->assertCount(15, $productos);
        foreach ($productos as $producto) {
            // 20 a 29 es el rango de uso interno: no identifica productos reales.
            $this->assertMatchesRegularExpression('/^2[0-9]{12}$/', $producto->codigo_barras);
            $suma = 0;
            foreach (str_split($producto->codigo_barras) as $i => $digito) {
                $suma += (int) $digito * ($i % 2 === 0 ? 1 : 3);
            }
            $this->assertSame(0, $suma % 10, "Dígito verificador de {$producto->nombre}");
            $this->assertImagen($this->get($producto->imagen_url)->assertOk()->baseResponse->getContent());
        }
        $this->assertTrue($productos->contains('stock', 0), 'Debe haber un producto agotado.');
    }

    public function test_el_inventario_muestra_vencidos_por_vencer_y_un_stock_minimo(): void
    {
        $this->sembrar();

        $dias = Producto::whereNotNull('fecha_vencimiento')->get()
            ->map(fn (Producto $p) => Fecha::diasDesdeHoy($p->fecha_vencimiento));
        $plazo = config('manodura.dias_aviso_vencimiento');
        $this->assertSame(1, $dias->filter(fn ($d) => $d < 0)->count(), 'Uno ya vencido.');
        $this->assertSame(2, $dias->filter(fn ($d) => $d >= 0 && $d <= $plazo)->count(), 'Dos por vencer.');
        $this->assertTrue($dias->every(fn ($d) => $d < 0 || $d <= $plazo || $d > 30), 'El resto, lejos.');
        $this->assertTrue(Producto::whereNull('fecha_vencimiento')->exists(), 'Alguno sin fecha.');
        // Los que avisan tienen stock: la demostración muestra el aviso.
        $this->assertCount(3, $this->app->make(ProductosServicio::class)->porVencer());

        $conMinimo = Producto::whereNotNull('stock_minimo')->get();
        $this->assertCount(1, $conMinimo);
        $this->assertLessThan($conMinimo[0]->stock_minimo, $conMinimo[0]->stock, 'Se ve como stock bajo.');
    }

    private function assertImagen(string $bytes): void
    {
        $datos = getimagesizefromstring($bytes);
        $this->assertSame('image/png', $datos['mime']);
        $this->assertGreaterThan(200, $datos[0]);
    }

    public function test_hay_solicitudes_en_todos_los_estados_y_formas_de_pago(): void
    {
        $this->sembrar();

        $this->assertEqualsCanonicalizing(ReglasReserva::ESTADOS, Reserva::distinct()->pluck('estado')->all());
        $this->assertEqualsCanonicalizing(
            ['efectivo', 'transferencia', 'credito', 'parcial'],
            Reserva::whereNotNull('forma_pago')->distinct()->pluck('forma_pago')->all(),
        );
        // Las activas aguantan varios días antes de vencer: sirven para preparar la sustentación.
        $this->assertGreaterThan(now()->addDays(6), Reserva::whereIn('estado', ReglasReserva::ACTIVOS)->min('vence_en'));
    }

    public function test_las_cuentas_son_ficticias_y_entran_con_la_clave_indicada(): void
    {
        $this->sembrar();

        $correos = Usuario::pluck('correo')->all();
        $this->assertCount(4, $correos); // tres clientes y el administrador
        $this->assertSame(4, Cliente::count()); // uno es de mostrador, sin cuenta
        foreach ($correos as $correo) {
            $this->assertStringEndsWith('@example.com', $correo);
            $this->postJson('/api/v1/auth/login', ['correo' => $correo, 'clave' => self::CLAVE])->assertOk();
        }
        $this->assertSame(4, DB::table('personal_access_tokens')->count(), 'El sembrado no debe dejar sesiones abiertas.');
    }

    public function test_un_cliente_queda_cerca_del_limite_de_credito_sin_superarlo(): void
    {
        $this->sembrar();

        $clientes = $this->comoAdmin()->getJson('/api/v1/clientes')->assertOk()->json('clientes');
        $usos = array_map(fn ($c) => $c['deuda'] / $c['limiteCredito'], $clientes);
        $this->assertGreaterThanOrEqual(0.9, max($usos));
        $this->assertLessThan(1, max($usos));
    }

    public function test_hay_comprobantes_por_aprobar_aprobado_y_rechazado_con_su_imagen(): void
    {
        $this->sembrar();

        $this->assertEqualsCanonicalizing(['por_aprobar', 'aprobado', 'rechazado'], Pago::distinct()->pluck('estado')->all());
        $pago = Pago::where('estado', 'por_aprobar')->sole();
        $this->assertImagen($this->comoAdmin()->get("/api/v1/archivos/{$pago->archivo_id}")->assertOk()->baseResponse->getContent());
    }

    public function test_el_stock_cuadra_con_sus_movimientos(): void
    {
        $this->seed(DatabaseSeeder::class);
        // Un plazo de retiro largo no debe dejar reservas anteriores al alta de sus productos.
        config(['manodura.reserva_horas_vencimiento' => 240]);
        $this->sembrar();

        foreach (Producto::all() as $producto) {
            $saldo = 0;
            foreach (MovimientoStock::where('producto_id', $producto->id)->orderBy('creado_en')->orderBy('id')->get() as $movimiento) {
                $saldo += $movimiento->delta;
                $this->assertSame($saldo, $movimiento->stock_resultante, $producto->nombre);
            }
            $this->assertSame($saldo, $producto->stock, $producto->nombre);
        }
    }

    public function test_la_deuda_cuadra_con_entregas_pagos_y_movimientos_manuales(): void
    {
        $this->sembrar();

        foreach (Cliente::all() as $cliente) {
            $esperada = Pago::where(['cliente_id' => $cliente->id, 'estado' => 'aprobado'])->sum('monto') * -1
                + Movimiento::where(['cliente_id' => $cliente->id, 'origen' => 'manual'])->sum('monto');
            foreach (Reserva::with('items')->where(['cliente_id' => $cliente->id, 'estado' => 'Entregada'])->get() as $reserva) {
                $esperada += ReglasReserva::totalEnCentavos($reserva->items) / 100 - $reserva->monto_pagado;
            }
            $deuda = $this->comoAdmin()->getJson("/api/v1/clientes/{$cliente->id}")->json('cliente.deuda');
            $this->assertEqualsWithDelta($esperada, $deuda, 0.001, $cliente->nombre);
        }
    }

    public function test_repetirlo_no_duplica_ni_cambia_nada(): void
    {
        $this->sembrar();
        $conteos = $this->conteos();
        $stock = Producto::orderBy('id')->pluck('stock')->all();

        $this->sembrar();

        $this->assertSame($conteos, $this->conteos());
        $this->assertSame($stock, Producto::orderBy('id')->pluck('stock')->all());
    }

    public function test_usa_el_administrador_existente_sin_enviarle_avisos(): void
    {
        Http::fake();
        $admin = Usuario::factory()->admin()->create();
        PushToken::create(['usuario_id' => $admin->id, 'token' => 'ExponentPushToken[admin-real]']);

        $this->sembrar();

        Http::assertNothingSent();
        $this->assertSame(1, Usuario::where('rol', 'admin')->count());
        // Después del sembrado los avisos vuelven a funcionar.
        $this->assertSame(AvisosServicio::class, $this->app->make(AvisosServicio::class)::class);
    }

    public function test_en_produccion_no_crea_un_administrador_de_demostracion(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        try {
            $this->app->make(DemoSeeder::class)->run();
            $this->fail('Se esperaba que el sembrado fallara.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('administrador', $e->getMessage());
        }
        $this->assertSame(0, array_sum($this->conteos()));
    }

    public function test_si_algo_falla_no_queda_nada_a_medias_y_el_reloj_vuelve_a_su_hora(): void
    {
        // El último código de la demostración ya está ocupado.
        Producto::factory()->create(['codigo_barras' => DemoSeeder::codigoBarras(15)]);
        $antes = $this->conteos();

        $this->assertStringContainsString('código de barras', $this->errorAlSembrar());

        $this->assertSame($antes, $this->conteos());
        $this->assertEqualsWithDelta(time(), now()->timestamp, 5);
    }

    public function test_las_fechas_quedan_repartidas_y_nunca_en_el_futuro(): void
    {
        $this->sembrar();

        $this->assertEqualsWithDelta(time(), now()->timestamp, 5);
        $this->assertGreaterThanOrEqual(6, Reserva::selectRaw('count(distinct creada_en::date) as dias')->value('dias'));
        foreach (['reservas' => 'creada_en', 'movimientos' => 'creado_en', 'movimientos_stock' => 'creado_en', 'pagos' => 'creado_en'] as $tabla => $columna) {
            $this->assertSame(0, DB::table($tabla)->where($columna, '>', now())->count(), $tabla);
        }
    }
}
