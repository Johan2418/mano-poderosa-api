<?php

namespace Tests\Feature;

use App\Models\Archivo;
use App\Models\Cliente;
use App\Models\Movimiento;
use App\Models\Pago;
use App\Models\Producto;
use App\Models\Reserva;
use App\Models\Usuario;
use App\Support\Fecha;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

class EsquemaTest extends TestCase
{
    use RefreshDatabase;

    private function movimiento(): Movimiento
    {
        $cliente = Cliente::factory()->create();

        return Movimiento::create([
            'cliente_id' => $cliente->id,
            'tipo' => 'cargo',
            'monto' => '10.00',
            'origen' => 'manual',
        ]);
    }

    public function test_movimientos_no_admite_update_ni_delete(): void
    {
        $movimiento = $this->movimiento();

        $this->assertThrows(
            fn () => DB::transaction(fn () => DB::table('movimientos')->where('id', $movimiento->id)->update(['descripcion' => 'x'])),
            QueryException::class,
            'El libro de movimientos no admite modificaciones ni borrados',
        );
        $this->assertThrows(
            fn () => DB::transaction(fn () => DB::table('movimientos')->where('id', $movimiento->id)->delete()),
            QueryException::class,
            'El libro de movimientos no admite modificaciones ni borrados',
        );
        $this->assertDatabaseHas('movimientos', ['id' => $movimiento->id, 'descripcion' => null]);
    }

    public function test_stock_negativo_es_rechazado(): void
    {
        $this->assertThrows(
            fn () => DB::transaction(fn () => Producto::factory()->create(['stock' => -1])),
            QueryException::class,
        );
    }

    public function test_codigo_unico_solo_entre_reservas_activas(): void
    {
        $cliente = Cliente::factory()->create();
        $reserva = fn (string $estado) => Reserva::factory()->create([
            'cliente_id' => $cliente->id,
            'codigo' => '1234',
            'estado' => $estado,
        ]);

        $reserva('Pendiente');
        $this->assertThrows(fn () => DB::transaction(fn () => $reserva('Pendiente')), QueryException::class);

        // Una reserva cerrada no ocupa el código.
        $reserva('Entregada');
        $this->assertSame(2, Reserva::where('codigo', '1234')->count());
    }

    public function test_sembrado_es_idempotente(): void
    {
        config(['manodura.admin.clave' => 'secreta123']);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(5, Producto::count());
        $this->assertSame(1, Usuario::where('rol', 'admin')->count());
        $this->assertSame(5, DB::table('movimientos_stock')->where('motivo', 'alta')->count());
        $this->assertSame(0, Cliente::count());
        // La secuencia queda por encima de los ids explícitos.
        $this->assertSame(6, Producto::factory()->create()->id);
    }

    public function test_sembrado_sin_clave_no_crea_administrador(): void
    {
        config(['manodura.admin.clave' => null]);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Usuario::count());
        $this->assertSame(5, Producto::count());
    }

    public function test_sembrado_demo_crea_clientes_solo_si_se_pide(): void
    {
        config(['manodura.sembrar_demo' => true]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(2, Cliente::count());
        $this->assertSame(2, Usuario::where('rol', 'cliente')->count());
        $this->assertSame('0990000001', Usuario::where('correo', 'ana@mitienda.com')->first()->cliente->telefono);
    }

    public function test_fechas_en_utc_con_milisegundos(): void
    {
        $zonaServidor = (new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
            config('database.connections.pgsql.username'),
            config('database.connections.pgsql.password'),
        ))->query('show timezone')->fetchColumn();

        // La conexión fuerza UTC aunque el servidor use otra zona por defecto.
        $this->assertSame('UTC', DB::selectOne('show timezone')->TimeZone);
        if ($zonaServidor !== 'UTC') {
            $this->assertNotSame('UTC', $zonaServidor);
        }
        $this->assertSame('UTC', date_default_timezone_get());

        $instante = Carbon::parse('2026-12-10T21:38:43.280Z');
        $usuario = Usuario::factory()->create();
        $usuario->forceFill(['creado_en' => $instante])->save();

        $this->assertSame('2026-12-10T21:38:43.280Z', Fecha::iso(Usuario::find($usuario->id)->creado_en));
        $this->assertSame(
            '2026-12-10T21:38:43.280',
            DB::selectOne("select to_char(creado_en at time zone 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.MS') as f from usuarios where id = ?", [$usuario->id])->f,
        );
    }

    public function test_relaciones_de_los_modelos(): void
    {
        $usuario = Usuario::factory()->create();
        $cliente = Cliente::factory()->create(['usuario_id' => $usuario->id]);
        $producto = Producto::factory()->create();
        $reserva = Reserva::factory()->create(['cliente_id' => $cliente->id]);
        $reserva->items()->create(['producto_id' => $producto->id, 'nombre' => 'X', 'precio' => '1.00', 'cantidad' => 2]);
        $archivo = Archivo::create([
            'mime' => 'image/png', 'tamano' => 3, 'datos' => 'abc', 'propietario_id' => $usuario->id,
        ]);
        $pago = Pago::create(['cliente_id' => $cliente->id, 'monto' => '5.00', 'archivo_id' => $archivo->id]);
        $movimiento = $cliente->movimientos()->create(['tipo' => 'pago', 'monto' => '5.00', 'origen' => 'comprobante']);

        $this->assertSame($cliente->id, $usuario->cliente->id);
        $this->assertSame($usuario->id, $cliente->usuario->id);
        $this->assertTrue($cliente->reservas->contains($reserva));
        $this->assertTrue($cliente->movimientos->contains($movimiento));
        $this->assertSame($cliente->id, $reserva->cliente->id);
        $this->assertSame(2, $reserva->items->first()->cantidad);
        $this->assertSame($cliente->id, $pago->cliente->id);
        $this->assertSame($archivo->id, $pago->archivo->id);
    }

    public function test_archivo_no_carga_ni_serializa_los_datos(): void
    {
        $usuario = Usuario::factory()->create();
        $cliente = Cliente::factory()->create();
        $archivo = Archivo::create([
            'mime' => 'image/png', 'tamano' => 3, 'datos' => 'abc', 'propietario_id' => $usuario->id,
        ]);
        Pago::create(['cliente_id' => $cliente->id, 'monto' => '5.00', 'archivo_id' => $archivo->id]);

        $cargado = Pago::with('archivo')->first()->archivo;
        $this->assertArrayNotHasKey('datos', $cargado->getAttributes());
        $this->assertArrayNotHasKey('datos', Archivo::find($archivo->id)->toArray());
        $this->assertArrayNotHasKey('datos', Archivo::query()->get()->first()->toArray());
        // Los datos solo se obtienen de forma explícita.
        $this->assertNotNull(Archivo::withoutGlobalScopes()->find($archivo->id)->getAttributes()['datos']);
        $this->assertArrayNotHasKey('datos', Archivo::withoutGlobalScopes()->find($archivo->id)->toArray());
    }
}
