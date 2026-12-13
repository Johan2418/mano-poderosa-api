<?php

namespace Tests\Feature;

use App\Exceptions\ErrorApp;
use App\Models\Cliente;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\PushToken;
use App\Models\Reserva;
use App\Models\ReservaItem;
use App\Models\Usuario;
use App\Services\ArchivosServicio;
use App\Services\AvisosServicio;
use App\Services\CuentasServicio;
use App\Services\ReservasServicio;
use App\Services\StockServicio;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class ReservasTest extends TestCase
{
    use RefreshDatabase;

    private const RUTA = '/api/v1/reservas';

    private Cliente $ana;

    protected function setUp(): void
    {
        parent::setUp();
        config(['manodura.reserva_horas_vencimiento' => 24, 'manodura.limite_credito_defecto' => 10]);
        // Productos 1 a 5 con los precios y el stock del sembrado.
        $this->seed(DatabaseSeeder::class);
        $this->ana = Cliente::factory()->create(['nombre' => 'Ana', 'usuario_id' => Usuario::factory()->create()->id]);
    }

    private function yo(): static
    {
        return $this->comoCliente($this->ana);
    }

    private function item(int $productoId, int $cantidad): array
    {
        return ['productoId' => $productoId, 'cantidad' => $cantidad];
    }

    private function reservar(array $items, array $extra = []): TestResponse
    {
        return $this->yo()->postJson(self::RUTA, ['items' => $items] + $extra);
    }

    /** Reserva creada por la API; devuelve su JSON. */
    private function reserva(array $items, array $extra = []): array
    {
        return $this->reservar($items, $extra)->assertCreated()->json('reserva');
    }

    private function avanzar(int $id, array $cuerpo = []): TestResponse
    {
        return $this->comoAdmin()->postJson(self::RUTA."/$id/avanzar", $cuerpo);
    }

    private function stockDe(int $productoId): int
    {
        return Producto::findOrFail($productoId)->stock;
    }

    private function tokenPush(Usuario $usuario, string $token): void
    {
        PushToken::create(['usuario_id' => $usuario->id, 'token' => $token]);
    }

    private function servicio(): ReservasServicio
    {
        return $this->app->make(ReservasServicio::class);
    }

    private function vencida(array $items): array
    {
        $r = $this->reserva($items);
        Reserva::whereKey($r['id'])->update(['vence_en' => now()->subMinute()]);

        return $r;
    }

    private function error(TestResponse $respuesta, int $estado, string $codigo): TestResponse
    {
        return $respuesta->assertStatus($estado)->assertJsonPath('error.codigo', $codigo);
    }

    // --- crear ---

    public function test_crear_descuenta_stock_genera_codigo_y_avisa_a_los_administradores(): void
    {
        Http::fake(['*' => Http::response(['data' => [['status' => 'ok']]])]);
        $this->tokenPush(Usuario::factory()->admin()->create(), 'ExponentPushToken[admin-1]');
        $this->tokenPush($this->ana->usuario, 'ExponentPushToken[cliente-1]');

        $r = $this->reserva([$this->item(1, 2), $this->item(2, 1), $this->item(1, 1)], ['nota' => 'Sin bolsa']);

        $this->assertSame([
            'id', 'clienteId', 'cliente', 'estado', 'codigo', 'nota', 'horaRetiro', 'venceEn', 'items', 'total',
            'formaPago', 'montoPagado', 'comprobanteArchivoId', 'entregadaEn', 'creadaEn', 'actualizadaEn',
        ], array_keys($r));
        $this->assertSame('Pendiente', $r['estado']);
        $this->assertSame('Sin bolsa', $r['nota']);
        $this->assertSame(6.1, $r['total']);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $r['codigo']);
        $this->assertSame(['id' => $this->ana->id, 'nombre' => 'Ana', 'telefono' => $this->ana->telefono], $r['cliente']);
        $this->assertSame([
            ['productoId' => 1, 'nombre' => 'Agua mineral 1L', 'precio' => 1.2, 'cantidad' => 3, 'subtotal' => 3.6],
            ['productoId' => 2, 'nombre' => 'Gaseosa cola 2L', 'precio' => 2.5, 'cantidad' => 1, 'subtotal' => 2.5],
        ], $r['items']);
        $this->assertNull($r['horaRetiro']);
        $this->assertEqualsWithDelta(now()->addDay()->timestamp, strtotime($r['venceEn']), 60);
        $this->assertSame(7, $this->stockDe(1));
        $this->assertSame(5, $this->stockDe(2));

        $movimiento = MovimientoStock::where('producto_id', 1)->orderByDesc('id')->first();
        $this->assertSame(
            [-3, 7, 'reserva', "reserva {$r['id']}", $this->ana->usuario_id],
            [$movimiento->delta, $movimiento->stock_resultante, $movimiento->motivo, $movimiento->referencia, $movimiento->usuario_id],
        );

        Http::assertSentCount(1);
        Http::assertSent(function (Request $peticion) use ($r) {
            $this->assertSame([[
                'to' => 'ExponentPushToken[admin-1]',
                'sound' => 'default', 'channelId' => 'default',
                'title' => 'Nuevo pedido',
                'body' => 'Ana reservó 2 producto(s) por $6.10.',
                'data' => ['tipo' => 'reserva_nueva', 'reservaId' => $r['id']],
            ]], json_decode($peticion->body(), true));

            return true;
        });
    }

    public function test_crear_sin_stock_en_el_segundo_producto_no_guarda_nada(): void
    {
        Http::fake();
        $this->tokenPush(Usuario::factory()->admin()->create(), 'ExponentPushToken[admin-1]');
        $movimientos = MovimientoStock::count();

        $this->error($this->reservar([$this->item(1, 1), $this->item(3, 999)]), 409, 'STOCK_INSUFICIENTE')
            ->assertJsonPath('error.detalles', ['productoId' => 3, 'disponible' => 4, 'solicitado' => 999]);

        $this->assertSame(0, Reserva::count());
        $this->assertSame(0, ReservaItem::count());
        $this->assertSame($movimientos, MovimientoStock::count());
        $this->assertSame(10, $this->stockDe(1));
        $this->assertSame(4, $this->stockDe(3));
        Http::assertNothingSent();
    }

    public function test_producto_inactivo_e_inexistente(): void
    {
        $inactivo = Producto::factory()->create(['stock' => 5, 'activo' => false]);

        $this->error($this->reservar([$this->item($inactivo->id, 1)]), 409, 'PRODUCTO_NO_DISPONIBLE');
        $this->error($this->reservar([$this->item(987654, 1)]), 404, 'NO_ENCONTRADO')
            ->assertJsonPath('error.mensaje', 'El producto 987654 no existe.');
        $this->assertSame(0, Reserva::count());
    }

    public static function cuerposInvalidos(): array
    {
        $item = ['productoId' => 1, 'cantidad' => 1];

        return [
            'sin items' => [[], 'items'],
            'carrito vacío' => [['items' => []], 'items'],
            'items texto' => [['items' => 'x'], 'items'],
            'items objeto' => [['items' => ['a' => $item]], 'items'],
            'más de 50' => [['items' => array_fill(0, 51, $item)], 'items'],
            'item que no es objeto' => [['items' => [5]], 'items.0'],
            'item sin producto' => [['items' => [['cantidad' => 1]]], 'items.0.productoId'],
            'producto arreglo' => [['items' => [['productoId' => [1], 'cantidad' => 1]]], 'items.0.productoId'],
            'producto cero' => [['items' => [['productoId' => 0, 'cantidad' => 1]]], 'items.0.productoId'],
            'producto fuera de rango' => [['items' => [['productoId' => 2147483648, 'cantidad' => 1]]], 'items.0.productoId'],
            'cantidad cero' => [['items' => [['productoId' => 1, 'cantidad' => 0]]], 'items.0.cantidad'],
            'cantidad decimal' => [['items' => [['productoId' => 1, 'cantidad' => 1.5]]], 'items.0.cantidad'],
            'cantidad excesiva' => [['items' => [['productoId' => 1, 'cantidad' => 1001]]], 'items.0.cantidad'],
            'cantidad objeto' => [['items' => [['productoId' => 1, 'cantidad' => ['a' => 1]]]], 'items.0.cantidad'],
            'nota larga' => [['items' => [$item], 'nota' => str_repeat('a', 501)], 'nota'],
            'nota arreglo' => [['items' => [$item], 'nota' => ['x']], 'nota'],
            'hora arreglo' => [['items' => [$item], 'horaRetiro' => ['x']], 'horaRetiro'],
            'hora número' => [['items' => [$item], 'horaRetiro' => 5], 'horaRetiro'],
        ];
    }

    #[DataProvider('cuerposInvalidos')]
    public function test_cuerpo_invalido_devuelve_400(array $cuerpo, string $campo): void
    {
        $respuesta = $this->error($this->yo()->postJson(self::RUTA, $cuerpo), 400, 'VALIDACION');
        $this->assertContains($campo, array_column($respuesta->json('error.detalles'), 'campo'));
        $this->assertSame(0, Reserva::count());
    }

    public function test_nota_que_no_es_utf8_devuelve_400(): void
    {
        $cuerpo = ['items' => [$this->item(1, 1)], 'nota' => "\xFF"];

        // En JSON no puede llegar; en un formulario sí.
        $this->error($this->yo()->post(self::RUTA, $cuerpo), 400, 'VALIDACION')
            ->assertJsonPath('error.detalles.0.campo', 'nota');
    }

    public function test_la_suma_de_repetidos_no_desborda(): void
    {
        $this->error($this->reservar(array_fill(0, 50, $this->item(1, 1000))), 409, 'STOCK_INSUFICIENTE')
            ->assertJsonPath('error.detalles.solicitado', 50000);
    }

    // --- hora de retiro ---

    public static function horasNoValidas(): array
    {
        return [
            'sin zona' => ['2030-12-11T18:00:00'],
            'sin segundos' => ['2030-12-11T18:00Z'],
            'solo fecha' => ['2030-12-11'],
            'texto' => ['mañana'],
            'zona sin minutos' => ['2030-12-11T18:00:00+05'],
            'zona sin dos puntos' => ['2030-12-11T18:00:00+0530'],
            'zona imposible' => ['2030-12-11T18:00:00+24:00'],
            'día imposible' => ['2030-02-30T18:00:00Z'],
            'no bisiesto' => ['2030-02-29T18:00:00Z'],
            'hora 24' => ['2030-12-11T24:00:00Z'],
            'segundo 60' => ['2030-12-11T23:59:60Z'],
            'minúsculas' => ['2030-12-11t18:00:00z'],
            'salto final' => ["2030-12-11T18:00:00Z\n"],
            'cinco cifras de año' => ['10000-01-01T00:00:00Z'],
            // Pasa el patrón, pero el vencimiento quedaría después del año 9999.
            'año 9999' => ['9999-12-31T23:59:59-05:00'],
        ];
    }

    #[DataProvider('horasNoValidas')]
    public function test_hora_de_retiro_no_valida_devuelve_400(string $hora): void
    {
        $this->error($this->reservar([$this->item(1, 1)], ['horaRetiro' => $hora]), 400, 'VALIDACION')
            ->assertJsonPath('error.detalles.0.campo', 'horaRetiro');
    }

    public static function horasValidas(): array
    {
        return [
            'UTC' => ['2030-12-11T18:00:00Z', '2030-12-11T18:00:00.000Z', '2030-12-12T18:00:00.000Z'],
            'con desfase' => ['2030-12-11T18:00:00-05:00', '2030-12-11T23:00:00.000Z', '2030-12-12T23:00:00.000Z'],
            'milisegundos' => ['2030-12-11T18:00:00.123Z', '2030-12-11T18:00:00.123Z', '2030-12-12T18:00:00.123Z'],
            'nanosegundos' => ['2030-12-11T18:00:00.123999999Z', '2030-12-11T18:00:00.123Z', '2030-12-12T18:00:00.123Z'],
            'bisiesto' => ['2032-02-29T18:00:00+05:30', '2032-02-29T12:30:00.000Z', '2032-03-01T12:30:00.000Z'],
            'muy lejana' => ['9999-12-30T00:00:00Z', '9999-12-30T00:00:00.000Z', '9999-12-31T00:00:00.000Z'],
        ];
    }

    #[DataProvider('horasValidas')]
    public function test_la_hora_de_retiro_se_guarda_en_utc_y_extiende_el_vencimiento(string $hora, string $utc, string $vence): void
    {
        $r = $this->reserva([$this->item(4, 1)], ['horaRetiro' => $hora]);
        $leida = $this->yo()->getJson(self::RUTA.'/'.$r['id'])->assertOk()->json('reserva');

        foreach ([$r, $leida] as $reserva) {
            $this->assertSame($utc, $reserva['horaRetiro']);
            $this->assertSame($vence, $reserva['venceEn']);
        }
    }

    public function test_hora_de_retiro_pasada(): void
    {
        $items = [$this->item(1, 1)];
        foreach (['2020-01-01T10:00:00Z', '0000-01-01T00:00:00+23:59', now()->subSeconds(90)->toIso8601ZuluString()] as $hora) {
            $this->error($this->reservar($items, ['horaRetiro' => $hora]), 400, 'HORA_RETIRO_INVALIDA')
                ->assertJsonPath('error.mensaje', 'La hora de retiro no puede estar en el pasado.');
        }
        // Se tolera un minuto de diferencia entre relojes.
        $this->reservar($items, ['horaRetiro' => now()->subSeconds(30)->toIso8601ZuluString()])->assertCreated();
    }

    // --- visibilidad del código y acceso ---

    public function test_admin_no_recibe_la_clave_codigo(): void
    {
        $r = $this->reserva([$this->item(4, 1)]);

        $this->comoAdmin()->getJson(self::RUTA.'/'.$r['id'])->assertOk()
            ->assertJsonMissingPath('reserva.codigo')
            ->assertJsonPath('reserva.cliente.nombre', 'Ana');
        $this->comoAdmin()->getJson(self::RUTA)->assertOk()->assertJsonMissingPath('reservas.0.codigo');
        $this->avanzar($r['id'])->assertOk()->assertJsonMissingPath('reserva.codigo');
        $this->comoAdmin()->postJson(self::RUTA."/{$r['id']}/cancelar")->assertOk()->assertJsonMissingPath('reserva.codigo');
        $this->yo()->getJson(self::RUTA.'/'.$r['id'])->assertJsonPath('reserva.codigo', $r['codigo']);
    }

    public function test_beto_no_ve_ni_modifica_reservas_de_ana(): void
    {
        $id = $this->reserva([$this->item(1, 1)])['id'];
        $beto = Cliente::factory()->create(['nombre' => 'Beto']);

        $ajena = $this->error($this->comoCliente($beto)->getJson(self::RUTA."/$id"), 404, 'NO_ENCONTRADO');
        $inexistente = $this->comoCliente($beto)->getJson(self::RUTA.'/999999')->assertNotFound();
        $this->assertSame($inexistente->json(), $ajena->json());
        $this->comoCliente($beto)->putJson(self::RUTA."/$id", ['items' => [$this->item(1, 2)]])->assertNotFound();
        $this->comoCliente($beto)->postJson(self::RUTA."/$id/cancelar")->assertNotFound();
        $this->comoCliente($beto)->getJson(self::RUTA)->assertOk()->assertExactJson(['reservas' => []]);
        $this->comoCliente($beto)->getJson(self::RUTA.'?clienteId='.$this->ana->id)->assertOk()->assertExactJson(['reservas' => []]);
        $this->yo()->getJson(self::RUTA."/$id")->assertJsonPath('reserva.estado', 'Pendiente');
    }

    public function test_un_administrador_no_puede_crear_reservas_y_otros_permisos(): void
    {
        $id = $this->reserva([$this->item(5, 1)])['id'];
        $cuerpo = ['items' => [$this->item(1, 1)]];

        $this->error($this->comoAdmin()->postJson(self::RUTA, $cuerpo), 403, 'PROHIBIDO');
        $this->error($this->comoAdmin()->putJson(self::RUTA."/$id", $cuerpo), 403, 'PROHIBIDO');
        $this->error($this->yo()->postJson(self::RUTA."/$id/avanzar"), 403, 'PROHIBIDO');
        $this->error($this->yo()->getJson(self::RUTA.'/abc'), 404, 'RUTA_NO_ENCONTRADA');
        Auth::forgetGuards();
        $this->withoutToken()->getJson(self::RUTA)->assertUnauthorized();
    }

    public function test_usuario_sin_cliente_asociado(): void
    {
        $id = $this->reserva([$this->item(5, 1)])['id'];
        $usuario = Usuario::factory()->create();

        foreach ([['GET', []], ['POST', ['items' => [$this->item(1, 1)]]]] as [$metodo, $cuerpo]) {
            $this->error($this->actingAs($usuario, 'sanctum')->json($metodo, self::RUTA, $cuerpo), 403, 'PROHIBIDO')
                ->assertJsonPath('error.mensaje', 'Tu usuario no tiene un cliente asociado.');
        }
        $this->actingAs($usuario, 'sanctum')->getJson(self::RUTA."/$id")->assertNotFound();
    }

    // --- listar ---

    public function test_listar_filtra_y_ordena_de_la_mas_reciente(): void
    {
        $a = $this->reserva([$this->item(1, 1)])['id'];
        $b = $this->reserva([$this->item(1, 1)])['id'];
        $beto = Cliente::factory()->create();
        $c = $this->comoCliente($beto)->postJson(self::RUTA, ['items' => [$this->item(2, 1)]])->assertCreated()->json('reserva.id');
        $this->avanzar($a)->assertOk();

        $ids = fn (string $filtro = '') => array_column($this->comoAdmin()->getJson(self::RUTA.$filtro)->assertOk()->json('reservas'), 'id');
        $this->assertSame([$c, $b, $a], $ids());
        $this->assertSame([$b, $a], $ids('?clienteId='.$this->ana->id));
        $this->assertSame([$a], $ids('?estado='.rawurlencode('En preparación')));
        $this->assertSame([], $ids('?clienteId=2147483647'));
        $this->assertSame([$b, $a], array_column($this->yo()->getJson(self::RUTA)->json('reservas'), 'id'));

        foreach (['estado=Otro', 'estado=', 'estado[]=Pendiente', 'clienteId=abc', 'clienteId=0', 'clienteId=', 'clienteId=2147483648', 'clienteId[]=1'] as $malo) {
            $this->error($this->comoAdmin()->getJson(self::RUTA.'?'.$malo), 400, 'VALIDACION');
        }
    }

    public function test_listar_no_consulta_por_cada_reserva(): void
    {
        $this->comoAdmin();
        $contar = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::RUTA)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $conItem = fn (string $codigo) => Reserva::factory()->create(['codigo' => $codigo])
            ->items()->create(['producto_id' => 1, 'nombre' => 'Agua', 'precio' => 1.2, 'cantidad' => 1]);
        $conItem('0001');
        $contar(); // la primera petición además resuelve el token
        $conUna = $contar();
        foreach (['0002', '0003', '0004', '0005'] as $codigo) {
            $conItem($codigo);
        }

        $this->assertSame($conUna, $contar());
    }

    // --- transiciones ---

    public function test_avanzar_paso_a_paso_y_avisar_al_cliente(): void
    {
        Http::fake(['*' => Http::response(['data' => [['status' => 'ok']]])]);
        $this->tokenPush($this->ana->usuario, 'ExponentPushToken[cliente-1]');
        $id = $this->reserva([$this->item(5, 1)])['id'];

        $this->avanzar($id)->assertOk()->assertJsonPath('reserva.estado', 'En preparación');
        Http::assertNothingSent();
        $this->avanzar($id, ['estado' => 'Lista para retirar'])->assertOk()->assertJsonPath('reserva.estado', 'Lista para retirar');
        Http::assertSentCount(1);
        Http::assertSent(function (Request $peticion) use ($id) {
            $this->assertSame([[
                'to' => 'ExponentPushToken[cliente-1]',
                'sound' => 'default', 'channelId' => 'default',
                'title' => 'Tu pedido está listo',
                'body' => "Tu reserva #$id está lista para retirar. Recuerda tu código.",
                'data' => ['tipo' => 'reserva_lista', 'reservaId' => $id],
            ]], json_decode($peticion->body(), true));

            return true;
        });

        // Desde Lista no se avanza: hay que entregar con código.
        $this->error($this->avanzar($id), 409, 'TRANSICION_INVALIDA')
            ->assertJsonPath('error.mensaje', 'No se puede pasar de "Lista para retirar" a "siguiente".')
            ->assertJsonPath('error.detalles', ['estadoActual' => 'Lista para retirar', 'siguientePermitido' => null]);
    }

    public function test_no_se_puede_saltar_ni_retroceder(): void
    {
        $id = $this->reserva([$this->item(5, 1)])['id'];

        $this->error($this->avanzar($id, ['estado' => 'Lista para retirar']), 409, 'TRANSICION_INVALIDA')
            ->assertJsonPath('error.mensaje', 'No se puede pasar de "Pendiente" a "Lista para retirar".')
            ->assertJsonPath('error.detalles.siguientePermitido', 'En preparación');
        $this->avanzar($id)->assertOk();
        $this->error($this->avanzar($id, ['estado' => 'Pendiente']), 409, 'TRANSICION_INVALIDA');
        foreach (['Otro', null, ['Pendiente']] as $malo) {
            $this->error($this->avanzar($id, ['estado' => $malo]), 400, 'VALIDACION');
        }
        $this->avanzar(999999)->assertNotFound();
    }

    // --- editar ---

    public function test_editar_ajusta_el_stock_por_diferencia(): void
    {
        $id = $this->reserva([$this->item(1, 2), $this->item(2, 2)])['id'];

        $r = $this->yo()->putJson(self::RUTA."/$id", ['items' => [$this->item(1, 3), $this->item(4, 1)], 'nota' => 'Cambio'])
            ->assertOk()->json('reserva');

        $this->assertSame('Cambio', $r['nota']);
        $this->assertSame([[1, 3], [4, 1]], array_map(fn ($i) => [$i['productoId'], $i['cantidad']], $r['items']));
        $this->assertSame(4.7, $r['total']);
        $this->assertSame([7, 6, 7], [$this->stockDe(1), $this->stockDe(2), $this->stockDe(4)]);
        $this->comoAdmin()->getJson('/api/v1/productos/2/movimientos-stock')
            ->assertJsonPath('movimientos.0.motivo', 'edicion_reserva')
            ->assertJsonPath('movimientos.0.delta', 2);
    }

    public function test_editar_sin_stock_no_cambia_nada(): void
    {
        $id = $this->reserva([$this->item(1, 2), $this->item(3, 1)], ['nota' => 'Original'])['id'];
        $antes = $this->yo()->getJson(self::RUTA."/$id")->json();
        $movimientos = MovimientoStock::count();

        $this->error(
            $this->yo()->putJson(self::RUTA."/$id", ['items' => [$this->item(1, 1), $this->item(3, 500)], 'nota' => 'Otra']),
            409, 'STOCK_INSUFICIENTE',
        );

        $this->assertSame($antes, $this->yo()->getJson(self::RUTA."/$id")->json());
        $this->assertSame([8, 3], [$this->stockDe(1), $this->stockDe(3)]);
        $this->assertSame($movimientos, MovimientoStock::count());
    }

    public function test_editar_solo_mientras_esta_pendiente(): void
    {
        $id = $this->reserva([$this->item(3, 1)])['id'];
        $this->avanzar($id)->assertOk();

        $this->error($this->yo()->putJson(self::RUTA."/$id", ['items' => [$this->item(3, 2)]]), 409, 'RESERVA_NO_EDITABLE')
            ->assertJsonPath('error.mensaje', 'Solo se puede editar una reserva Pendiente.')
            ->assertJsonPath('error.detalles', ['estado' => 'En preparación']);
        $this->assertSame(3, $this->stockDe(3));
    }

    public function test_editar_conserva_nombre_y_precio_copiados(): void
    {
        $id = $this->reserva([$this->item(1, 2)])['id'];
        Producto::whereKey(1)->update(['precio' => 9, 'nombre' => 'Agua nueva', 'activo' => false]);
        Producto::whereKey(2)->update(['precio' => 3.25]);

        // Un producto inactivo se puede mantener o reducir, pero no aumentar.
        $r = $this->yo()->putJson(self::RUTA."/$id", ['items' => [$this->item(1, 1), $this->item(2, 1)]])->assertOk()->json('reserva');
        $this->assertSame(['Agua mineral 1L', 1.2], [$r['items'][0]['nombre'], $r['items'][0]['precio']]);
        $this->assertSame(3.25, $r['items'][1]['precio']);
        $this->error($this->yo()->putJson(self::RUTA."/$id", ['items' => [$this->item(1, 2)]]), 409, 'PRODUCTO_NO_DISPONIBLE');
    }

    public function test_editar_distingue_omitido_de_null(): void
    {
        $r = $this->reserva([$this->item(1, 1)], ['nota' => 'Sin bolsa', 'horaRetiro' => '2030-12-11T18:00:00Z']);
        $ruta = self::RUTA.'/'.$r['id'];
        $items = ['items' => [$this->item(1, 1)]];

        $this->yo()->putJson($ruta, $items)->assertOk()
            ->assertJsonPath('reserva.nota', 'Sin bolsa')
            ->assertJsonPath('reserva.horaRetiro', '2030-12-11T18:00:00.000Z')
            ->assertJsonPath('reserva.venceEn', '2030-12-12T18:00:00.000Z');

        $sinHora = $this->yo()->putJson($ruta, $items + ['horaRetiro' => null])->assertOk()
            ->assertJsonPath('reserva.nota', 'Sin bolsa')
            ->assertJsonPath('reserva.horaRetiro', null)->json('reserva');
        // Sin hora de retiro, el plazo corre desde la creación.
        $this->assertSame(strtotime($r['creadaEn']) + 24 * 3600, strtotime($sinHora['venceEn']));

        $this->yo()->putJson($ruta, $items + ['nota' => null])->assertOk()->assertJsonPath('reserva.nota', null);
        $this->yo()->putJson($ruta, $items + ['nota' => 'Otra'])->assertOk()->assertJsonPath('reserva.nota', 'Otra');
        $this->yo()->putJson($ruta, $items + ['nota' => '  '])->assertOk()->assertJsonPath('reserva.nota', null);
        $this->error($this->yo()->putJson($ruta, $items + ['horaRetiro' => '2020-01-01T00:00:00Z']), 400, 'HORA_RETIRO_INVALIDA');
    }

    // --- cancelar ---

    public function test_el_cliente_cancela_en_pendiente_o_en_preparacion_y_el_stock_vuelve(): void
    {
        $a = $this->reserva([$this->item(5, 1)])['id'];
        $b = $this->reserva([$this->item(5, 1)])['id'];
        $this->avanzar($b)->assertOk();

        foreach ([$a, $b] as $id) {
            $this->yo()->postJson(self::RUTA."/$id/cancelar")->assertOk()->assertJsonPath('reserva.estado', 'Cancelada');
            $this->assertSame($this->ana->usuario_id, Reserva::find($id)->cancelada_por);
        }
        $this->assertSame(5, $this->stockDe(5));
        $this->assertSame('cancelacion', MovimientoStock::orderByDesc('id')->first()->motivo);
    }

    public function test_una_reserva_lista_solo_la_cancela_el_administrador(): void
    {
        $id = $this->reserva([$this->item(5, 2)])['id'];
        $this->avanzar($id)->assertOk();
        $this->avanzar($id)->assertOk();

        $this->error($this->yo()->postJson(self::RUTA."/$id/cancelar"), 409, 'TRANSICION_INVALIDA')
            ->assertJsonPath('error.mensaje', 'Tu pedido ya está listo: solo el administrador puede cancelarlo.');
        $this->comoAdmin()->postJson(self::RUTA."/$id/cancelar")->assertOk()->assertJsonPath('reserva.estado', 'Cancelada');
        $this->assertSame(5, $this->stockDe(5));
    }

    public function test_un_estado_final_no_admite_mas_cambios(): void
    {
        $id = $this->reserva([$this->item(5, 1)])['id'];

        foreach (['Cancelada', 'Entregada', 'Vencida'] as $final) {
            Reserva::whereKey($id)->update(['estado' => $final]);
            $this->error($this->comoAdmin()->postJson(self::RUTA."/$id/cancelar"), 409, 'TRANSICION_INVALIDA')
                ->assertJsonPath('error.mensaje', "La reserva ya está \"$final\".")
                ->assertJsonPath('error.detalles', ['estadoActual' => $final]);
            $this->error($this->avanzar($id), 409, 'TRANSICION_INVALIDA');
            $this->error($this->yo()->putJson(self::RUTA."/$id", ['items' => [$this->item(5, 2)]]), 409, 'RESERVA_NO_EDITABLE');
        }
        $this->assertSame(4, $this->stockDe(5));
    }

    // --- código de retiro ---

    /** Servicio cuyos códigos salen de una lista fija. */
    private function servicioConCodigos(array $codigos): ReservasServicio
    {
        $servicio = new class($this->app->make(StockServicio::class), $this->app->make(CuentasServicio::class), $this->app->make(AvisosServicio::class), $this->app->make(ArchivosServicio::class)) extends ReservasServicio
        {
            public array $codigos = [];

            protected function elegirCodigo(array $enUso): string
            {
                return array_shift($this->codigos);
            }
        };
        $servicio->codigos = $codigos;

        return $servicio;
    }

    public function test_las_reservas_activas_no_repiten_codigo(): void
    {
        Producto::whereKey(1)->update(['stock' => 60]);
        $codigos = [];
        for ($i = 0; $i < 15; $i++) {
            $codigos[] = $this->reserva([$this->item(1, 1)])['codigo'];
        }
        $this->assertCount(15, array_unique($codigos));
    }

    public function test_un_codigo_repetido_se_reintenta_con_otro(): void
    {
        Reserva::factory()->create(['codigo' => '1111']);
        Reserva::factory()->create(['codigo' => '2222', 'estado' => 'Cancelada']);
        $servicio = $this->servicioConCodigos(['1111', '1111', '2222']);

        $r = $servicio->crear($this->ana->usuario, [$this->item(1, 1)], null, null);

        // 2222 quedó libre al cancelarse la otra reserva.
        $this->assertSame('2222', $r->codigo);
        $this->assertSame([], $servicio->codigos);
        $this->assertSame(9, $this->stockDe(1));
    }

    public function test_sin_codigos_disponibles_devuelve_conflicto(): void
    {
        Reserva::factory()->create(['codigo' => '1111']);
        $servicio = $this->servicioConCodigos(array_fill(0, 25, '1111'));

        try {
            $servicio->crear($this->ana->usuario, [$this->item(1, 1)], null, null);
            $this->fail('Debió agotar los intentos.');
        } catch (ErrorApp $e) {
            $this->assertSame([409, 'CODIGO_NO_DISPONIBLE'], [$e->estado, $e->codigo]);
        }
        $this->assertCount(5, $servicio->codigos); // 20 intentos
        $this->assertSame(1, Reserva::count());
        $this->assertSame(10, $this->stockDe(1));
    }

    public function test_otra_violacion_de_unicidad_no_se_reintenta_ni_revela_el_codigo(): void
    {
        DB::statement('CREATE UNIQUE INDEX prueba_nota ON reservas (nota, codigo)');
        Reserva::factory()->create(['codigo' => '7391', 'nota' => 'x', 'estado' => 'Cancelada']);
        $servicio = $this->servicioConCodigos(['7391', '8888']);

        try {
            $servicio->crear($this->ana->usuario, [$this->item(1, 1)], 'x', null);
            $this->fail('Debió fallar.');
        } catch (QueryException $e) {
            $this->assertSame('23505', $e->errorInfo[0]);
            // Es lo que se escribiría en el log, incluidas las excepciones previas.
            $this->assertStringNotContainsString('7391', (string) $e);
            $this->assertStringNotContainsString('7391', json_encode([$e->getBindings(), $e->errorInfo]));
            // Sí se conservan el SQLSTATE y la restricción para poder diagnosticar.
            $this->assertStringContainsString('SQLSTATE[23505]', $e->getMessage());
            $this->assertStringContainsString('prueba_nota', $e->getMessage());
            $this->assertSame([], $e->getBindings());
        }
        $this->assertSame(['8888'], $servicio->codigos);
    }

    public function test_un_deadlock_conserva_el_sqlstate_sin_los_datos(): void
    {
        $original = new PDOException('SQLSTATE[40P01]: Deadlock detected: ERROR: deadlock detected DETAIL: Key (codigo)=(7391)');
        $original->errorInfo = ['40P01', 7, 'ERROR: deadlock detected DETAIL: Key (codigo)=(7391)'];
        $consulta = new QueryException('pgsql', 'insert into "reservas" ("codigo") values (?)', ['7391'], $original);
        // Así lo envuelve Laravel: sin errorInfo propio y con el mensaje completo.
        $deadlock = new DeadlockException($consulta->getMessage(), 0, $consulta);

        $sanea = new ReflectionMethod(ReservasServicio::class, 'sinDatos');
        $e = $sanea->invoke($this->servicio(), $deadlock);

        $this->assertSame('40P01', $e->errorInfo[0]);
        $this->assertStringContainsString('SQLSTATE[40P01]', $e->getMessage());
        $this->assertSame([], $e->getBindings());
        $this->assertStringNotContainsString('7391', (string) $e);
        $this->assertNull($e->getPrevious()->getPrevious());
    }

    // --- avisos ---

    public function test_expo_caido_no_impide_reservar(): void
    {
        $this->tokenPush(Usuario::factory()->admin()->create(), 'ExponentPushToken[admin-1]');
        Http::fake(fn () => throw new ConnectionException('sin red'));

        $this->reservar([$this->item(1, 1)])->assertCreated();
        $this->assertSame(1, Reserva::count());
    }

    // --- límite de crédito ---

    public function test_bloquea_nuevas_reservas_si_la_deuda_supera_el_limite(): void
    {
        $this->app->make(CuentasServicio::class)->anotar($this->ana->id, 'cargo', 12, 'manual', null, 'Deuda', null);
        $items = [$this->item(1, 1)];
        $limite = fn ($valor) => $this->comoAdmin()
            ->patchJson("/api/v1/clientes/{$this->ana->id}/limite-credito", ['limiteCredito' => $valor])->assertOk();

        $detalles = $this->error($this->reservar($items), 409, 'LIMITE_CREDITO_SUPERADO')->json('error.detalles');
        $this->assertEquals(['deuda' => 12, 'limiteCredito' => 10], $detalles);
        $this->assertSame(10, $this->stockDe(1));

        $limite(20);
        $this->ana->refresh();
        $this->reservar($items)->assertCreated();
        $limite(null);
        $this->error($this->reservar($items), 409, 'LIMITE_CREDITO_SUPERADO');
    }

    public function test_deuda_igual_al_limite_todavia_permite_reservar(): void
    {
        $this->app->make(CuentasServicio::class)->anotar($this->ana->id, 'cargo', 10, 'manual', null, 'Deuda', null);

        $this->reservar([$this->item(1, 1)])->assertCreated();
    }

    // --- vencimiento ---

    public function test_una_reserva_vencida_devuelve_stock_no_genera_cargo_y_se_marca_al_listar(): void
    {
        $r = $this->reserva([$this->item(1, 3)]);
        $this->avanzar($r['id'])->assertOk();
        $this->assertSame(7, $this->stockDe(1));
        Reserva::whereKey($r['id'])->update(['vence_en' => now()->subMinute()]);

        $this->yo()->getJson(self::RUTA)->assertOk()
            ->assertJsonPath('reservas.0.id', $r['id'])
            ->assertJsonPath('reservas.0.estado', 'Vencida');
        $this->assertSame(10, $this->stockDe(1));
        $this->assertSame(0.0, $this->app->make(CuentasServicio::class)->deuda($this->ana->id));
        $this->comoAdmin()->getJson('/api/v1/productos/1/movimientos-stock')
            ->assertJsonPath('movimientos.0.motivo', 'vencimiento')
            ->assertJsonPath('movimientos.0.delta', 3)
            ->assertJsonPath('movimientos.0.usuarioId', null);
        $this->comoAdmin()->postJson(self::RUTA."/{$r['id']}/cancelar")->assertStatus(409);
    }

    public function test_obtener_tambien_vence(): void
    {
        $r = $this->vencida([$this->item(1, 1)]);

        $this->yo()->getJson(self::RUTA.'/'.$r['id'])->assertOk()->assertJsonPath('reserva.estado', 'Vencida');
    }

    public function test_vencer_dos_veces_devuelve_el_stock_una_sola_vez(): void
    {
        $this->vencida([$this->item(1, 3), $this->item(2, 1)]);
        $vigente = $this->reserva([$this->item(1, 1)]);
        $this->assertSame([6, 5], [$this->stockDe(1), $this->stockDe(2)]);

        $this->assertSame(1, $this->servicio()->vencerExpiradas());
        $this->assertSame(0, $this->servicio()->vencerExpiradas());

        $this->assertSame([9, 6], [$this->stockDe(1), $this->stockDe(2)]);
        $this->assertSame(2, MovimientoStock::where('motivo', 'vencimiento')->count());
        $this->assertSame('Pendiente', Reserva::find($vigente['id'])->estado);
    }

    public function test_si_una_falla_se_registra_y_las_demas_vencen(): void
    {
        $mala = $this->vencida([$this->item(1, 1), $this->item(2, 1)]);
        $buena = $this->vencida([$this->item(3, 1)]);
        // Devolver el producto 2 desbordaría el stock: la primera reserva falla a la mitad.
        Producto::whereKey(2)->update(['stock' => StockServicio::MAXIMO]);
        Log::shouldReceive('error')->once()
            ->withArgs(fn ($mensaje) => str_starts_with($mensaje, "[vencimiento] No se pudo vencer la reserva {$mala['id']}: "));

        $lista = $this->yo()->getJson(self::RUTA)->assertOk()->json('reservas');

        $this->assertSame([$buena['id'] => 'Vencida', $mala['id'] => 'Pendiente'], array_column($lista, 'estado', 'id'));
        $this->assertSame(4, $this->stockDe(3));
        $this->assertSame(9, $this->stockDe(1)); // se deshizo lo devuelto a medias
    }

    public function test_si_falla_la_busqueda_de_vencidas_se_listan_igual(): void
    {
        $this->reserva([$this->item(1, 1)]);
        Log::shouldReceive('error')->once();
        $falla = true;
        DB::beforeExecuting(function (string $sql) use (&$falla) {
            if ($falla && str_contains($sql, '"vence_en" <=')) {
                $falla = false;
                throw new RuntimeException('base ocupada');
            }
        });

        $this->assertCount(1, $this->yo()->getJson(self::RUTA)->assertOk()->json('reservas'));
        $this->assertFalse($falla);
    }

    public function test_el_comando_vence_y_esta_programado(): void
    {
        $this->vencida([$this->item(1, 1)]);

        $this->artisan('reservas:vencer')->expectsOutput('1 reserva(s) vencida(s).')->assertSuccessful();
        $this->artisan('reservas:vencer')->doesntExpectOutputToContain('vencida')->assertSuccessful();

        $evento = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains((string) $e->command, 'reservas:vencer'));
        $this->assertNotNull($evento);
        $this->assertSame('*/'.config('manodura.intervalo_vencimiento_minutos').' * * * *', $evento->expression);
        $this->assertTrue($evento->withoutOverlapping);
    }
}
