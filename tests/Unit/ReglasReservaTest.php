<?php

namespace Tests\Unit;

use App\Console\Commands\VencerReservas;
use App\Support\ReglasReserva;
use Cron\CronExpression;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ReglasReservaTest extends TestCase
{
    private function item(int $productoId, int $cantidad): array
    {
        return ['productoId' => $productoId, 'cantidad' => $cantidad];
    }

    public function test_calcular_diferencias(): void
    {
        $this->assertSame([1 => 3, 2 => 1], ReglasReserva::calcularDiferencias(
            [$this->item(1, 2)],
            [$this->item(1, 5), $this->item(2, 1)],
        ));
    }

    public function test_calcular_diferencias_ordena_por_id_y_omite_lo_que_no_cambia(): void
    {
        $this->assertSame([2 => 4, 5 => -2, 9 => -1], ReglasReserva::calcularDiferencias(
            [$this->item(9, 3), $this->item(5, 2), $this->item(7, 1)],
            [$this->item(9, 2), $this->item(7, 1), $this->item(2, 4)],
        ));
    }

    public function test_agrupar_items_suma_repetidos_y_ordena_por_id(): void
    {
        $this->assertSame(
            [$this->item(1, 3), $this->item(2, 1)],
            ReglasReserva::agruparItems([$this->item(2, 1), $this->item(1, 2), $this->item(1, 1)]),
        );
    }

    public function test_generar_codigo_produce_4_digitos(): void
    {
        $this->assertSame('0042', ReglasReserva::generarCodigo(fn () => 42));
        $this->assertMatchesRegularExpression('/^\d{4}$/', ReglasReserva::generarCodigo());
    }

    public function test_efectos_de_entrega_por_forma_de_pago(): void
    {
        $this->assertSame(['cargo' => 10.0, 'pago' => 10.0], ReglasReserva::efectosDeEntrega(10, 'efectivo', null));
        $this->assertSame(['cargo' => 10.0, 'pago' => 10.0], ReglasReserva::efectosDeEntrega(10, 'transferencia', null));
        $this->assertSame(['cargo' => 10.0, 'pago' => 0.0], ReglasReserva::efectosDeEntrega(10, 'credito', null));
        $this->assertSame(['cargo' => 10.0, 'pago' => 4.0], ReglasReserva::efectosDeEntrega(10, 'parcial', 4));

        $this->expectException(InvalidArgumentException::class);
        ReglasReserva::efectosDeEntrega(10, 'trueque', null);
    }

    public function test_total_en_centavos_enteros(): void
    {
        // 0.1 * 3 y 1.15 * 100 no son exactos en coma flotante.
        $this->assertSame(11530, ReglasReserva::totalEnCentavos([
            ['precio' => 0.1, 'cantidad' => 3], ['precio' => 1.15, 'cantidad' => 100],
        ]));
        // El pedido más caro posible cabe en un entero.
        $this->assertSame(49999999995000000, ReglasReserva::totalEnCentavos([['precio' => 9999999999.0, 'cantidad' => 50000]]));
    }

    public function test_expresion_cron_valida_para_cualquier_intervalo(): void
    {
        $this->assertSame('*/5 * * * *', VencerReservas::expresionCron(5));
        foreach (range(1, 59) as $minutos) {
            $this->assertTrue(CronExpression::isValidExpression(VencerReservas::expresionCron($minutos)), "Intervalo $minutos");
        }
        // Fuera de rango se ajusta al extremo más cercano.
        $this->assertSame('*/1 * * * *', VencerReservas::expresionCron(0));
        $this->assertSame('*/59 * * * *', VencerReservas::expresionCron(120));
    }
}
