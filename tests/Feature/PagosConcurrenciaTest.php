<?php

namespace Tests\Feature;

use App\Models\Archivo;
use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Usuario;
use App\Services\ArchivosServicio;
use App\Services\PagosServicio;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SubeArchivos;
use Tests\TestCase;

/** Usa una segunda conexión real, así que los datos se confirman y se borran al final. */
class PagosConcurrenciaTest extends TestCase
{
    use RefreshDatabase, SubeArchivos;

    protected $connectionsToTransact = [];

    private Pago $pago;

    private Cliente $cliente;

    private Usuario $admin;

    private Usuario $duenio;

    private int $archivoId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.otra' => config('database.connections.pgsql')]);
        $this->admin = Usuario::factory()->admin()->create();
        $this->duenio = Usuario::factory()->create();
        $this->cliente = Cliente::factory()->create(['usuario_id' => $this->duenio->id]);
        $this->archivoId = $this->app->make(ArchivosServicio::class)->guardar($this->subido(self::PNG.'x'), $this->duenio)->id;
        $this->pago = Pago::create(['cliente_id' => $this->cliente->id, 'monto' => '8.00', 'archivo_id' => $this->archivoId]);
        // Si algo esperara un bloqueo, fallaría en vez de colgar la prueba.
        DB::statement("SET lock_timeout = '1s'");
    }

    protected function tearDown(): void
    {
        DB::connection('otra')->disconnect();
        DB::statement('SET lock_timeout = 0');
        DB::table('pagos')->where('id', $this->pago->id)->delete();
        Archivo::whereKey($this->archivoId)->delete();
        Cliente::whereKey($this->cliente->id)->delete();
        Usuario::whereKey([$this->admin->id, $this->duenio->id])->delete();
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function operaciones(): array
    {
        return ['aprobar' => ['aprobar'], 'rechazar' => ['rechazar']];
    }

    #[DataProvider('operaciones')]
    public function test_aprobar_y_rechazar_esperan_el_bloqueo_de_la_fila_del_pago(string $operacion): void
    {
        $servicio = $this->app->make(PagosServicio::class);
        $otra = DB::connection('otra');
        $otra->beginTransaction();
        $otra->select('SELECT id FROM pagos WHERE id = ? FOR UPDATE', [$this->pago->id]);

        try {
            $operacion === 'aprobar'
                ? $servicio->aprobar($this->pago->id, $this->admin)
                : $servicio->rechazar($this->pago->id, $this->admin, 'Ilegible');
            $this->fail("{$operacion} no esperó el bloqueo del pago.");
        } catch (QueryException $e) {
            // 55P03 = lock_not_available: se agotó lock_timeout esperando la fila.
            $this->assertSame('55P03', $e->errorInfo[0]);
            // Debe fallar el SELECT que bloquea el pago, no un UPDATE posterior de la misma fila.
            $this->assertStringStartsWith('select', strtolower(ltrim($e->getSql())));
            $this->assertStringContainsString('for update', strtolower($e->getSql()));
            $this->assertStringContainsString('"pagos"', $e->getSql());
        } finally {
            $otra->rollBack();
        }

        $this->assertSame('por_aprobar', $this->pago->fresh()->estado);
        $this->assertSame(0, DB::table('movimientos')->where('cliente_id', $this->cliente->id)->count());
    }
}
