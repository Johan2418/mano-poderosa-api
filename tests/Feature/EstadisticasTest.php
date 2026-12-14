<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Reserva;
use App\Models\ReservaItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EstadisticasTest extends TestCase
{
    use RefreshDatabase;

    private const RUTA = '/api/v1/estadisticas';

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        config(['manodura.tienda_zona_horaria' => 'America/Guayaquil']);
        // 13 de diciembre, 10:00 en Guayaquil (UTC-5).
        $this->travelTo('2026-12-13T15:00:00Z');
        $this->cliente = Cliente::factory()->create();
    }

    /** Reserva creada en ese instante (UTC) con ítems [precio, cantidad]; entregada en otro, si se indica. */
    private function reserva(string $creada, array $items, ?string $entregada = null, string $estado = 'Pendiente'): Reserva
    {
        $reserva = Reserva::factory()->create([
            'cliente_id' => $this->cliente->id,
            'estado' => $entregada ? 'Entregada' : $estado,
            'creada_en' => $creada,
            'entregada_en' => $entregada,
            'forma_pago' => $entregada ? 'efectivo' : null,
        ]);
        foreach ($items as [$precio, $cantidad]) {
            ReservaItem::create([
                'reserva_id' => $reserva->id, 'producto_id' => Producto::factory()->create()->id, 'nombre' => 'Producto', 'precio' => $precio, 'cantidad' => $cantidad,
            ]);
        }

        return $reserva;
    }

    private function dia(string $fecha, int $pedidos = 0, int $entregados = 0, float|int $ventas = 0): array
    {
        return compact('fecha', 'pedidos', 'entregados', 'ventas');
    }

    public function test_sin_datos_devuelve_los_7_dias_en_cero_del_mas_viejo_a_hoy(): void
    {
        $this->comoAdmin()->getJson(self::RUTA)->assertOk()->assertExactJson([
            'dias' => [
                $this->dia('2026-12-07'), $this->dia('2026-12-08'), $this->dia('2026-12-09'), $this->dia('2026-12-10'),
                $this->dia('2026-12-11'), $this->dia('2026-12-12'), $this->dia('2026-12-13'),
            ],
            'totales' => ['pedidos' => 0, 'entregados' => 0, 'ventas' => 0],
        ]);
    }

    public function test_cuenta_pedidos_por_dia_de_creacion_y_ventas_por_dia_de_entrega(): void
    {
        // Creada el 11 y entregada el 12: suma un pedido el 11 y una venta el 12.
        $this->reserva('2026-12-11T15:00:00Z', [[1.10, 2], [0.35, 3]], entregada: '2026-12-12T16:00:00Z');
        $this->reserva('2026-12-12T15:00:00Z', [[0.10, 1], [0.20, 1]], entregada: '2026-12-12T18:00:00Z');
        $this->reserva('2026-12-13T14:00:00Z', [[5, 1]], estado: 'Cancelada');
        $this->reserva('2026-12-13T14:30:00Z', [[5, 1]], estado: 'Lista para retirar');
        $this->reserva('2026-12-01T15:00:00Z', [[9, 1]], entregada: '2026-12-02T15:00:00Z'); // fuera del rango

        $r = $this->comoAdmin()->getJson(self::RUTA)->assertOk();

        $this->assertSame([
            $this->dia('2026-12-07'), $this->dia('2026-12-08'), $this->dia('2026-12-09'), $this->dia('2026-12-10'),
            $this->dia('2026-12-11', pedidos: 1),
            $this->dia('2026-12-12', pedidos: 1, entregados: 2, ventas: 3.55),
            $this->dia('2026-12-13', pedidos: 2),
        ], $r->json('dias'));
        $this->assertSame(['pedidos' => 4, 'entregados' => 2, 'ventas' => 3.55], $r->json('totales'));
    }

    public function test_los_dias_son_los_de_la_tienda_cerca_de_medianoche(): void
    {
        $this->travelTo('2026-12-14T04:59:00Z'); // 23:59 del 13 en la tienda: hoy sigue siendo el 13
        $this->reserva('2026-12-13T04:59:00Z', [[1, 1]]);  // 23:59 del 12
        $this->reserva('2026-12-13T05:00:00Z', [[1, 1]]);  // 00:00 del 13
        $this->reserva('2026-12-14T04:00:00Z', [[2, 1]], entregada: '2026-12-14T04:30:00Z'); // 23:30 del 13

        $dias = $this->comoAdmin()->getJson(self::RUTA.'?dias=2')->assertOk()->json('dias');

        $this->assertSame([
            $this->dia('2026-12-12', pedidos: 1),
            $this->dia('2026-12-13', pedidos: 2, entregados: 1, ventas: 2),
        ], $dias);
    }

    public function test_un_dia_y_31_dias(): void
    {
        $this->reserva('2026-11-13T15:00:00Z', [[1, 1]]); // hace 30 días: entra en 31

        $this->assertSame([$this->dia('2026-12-13')], $this->comoAdmin()->getJson(self::RUTA.'?dias=1')->assertOk()->json('dias'));

        $r = $this->comoAdmin()->getJson(self::RUTA.'?dias=31')->assertOk();
        $this->assertCount(31, $r->json('dias'));
        $this->assertSame($this->dia('2026-11-13', pedidos: 1), $r->json('dias.0'));
        $this->assertSame('2026-12-13', $r->json('dias.30.fecha'));
    }

    public static function diasInvalidos(): array
    {
        return [['0'], ['32'], ['-1'], ['7.5'], ['siete'], [''], ['2147483648']];
    }

    #[DataProvider('diasInvalidos')]
    public function test_dias_fuera_de_rango_devuelve_400(string $dias): void
    {
        $this->comoAdmin()->getJson(self::RUTA.'?dias='.urlencode($dias))
            ->assertStatus(400)
            ->assertJsonPath('error.codigo', 'VALIDACION')
            ->assertJsonPath('error.detalles.0', ['campo' => 'dias', 'mensaje' => 'dias debe ser un número entero entre 1 y 31.']);
    }

    public function test_dias_como_lista_devuelve_400(): void
    {
        $this->comoAdmin()->getJson(self::RUTA.'?dias[]=7')->assertStatus(400)->assertJsonPath('error.detalles.0.campo', 'dias');
    }

    public function test_solo_el_administrador(): void
    {
        $this->comoCliente()->getJson(self::RUTA)->assertForbidden()->assertJsonPath('error.codigo', 'PROHIBIDO');
        Auth::forgetGuards();
        $this->withoutToken()->getJson(self::RUTA)->assertUnauthorized();
    }
}
