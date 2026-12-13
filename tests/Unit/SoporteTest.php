<?php

namespace Tests\Unit;

use App\Support\Dinero;
use App\Support\Fecha;
use App\Support\Telefono;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class SoporteTest extends TestCase
{
    public function test_dinero_en_centavos(): void
    {
        $this->assertSame(115, Dinero::centavos('1.15'));
        $this->assertSame(1750, Dinero::centavos(17.5));
        $this->assertSame(300, Dinero::centavos(3));
        $this->assertSame(1.2, Dinero::numero(120));
    }

    public function test_telefono_solo_digitos(): void
    {
        $this->assertSame('0990000001', Telefono::normalizar('+099 000-0001'));
        $this->assertSame('', Telefono::normalizar(null));
    }

    public function test_fecha_iso_convierte_a_utc(): void
    {
        $this->assertNull(Fecha::iso(null));
        $this->assertSame('2026-12-10T21:38:43.280Z', Fecha::iso(Carbon::parse('2026-12-10T16:38:43.280-05:00')));
    }
}
