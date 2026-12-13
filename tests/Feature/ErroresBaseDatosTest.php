<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Reserva;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\SubeArchivos;
use Tests\TestCase;

/** Traducción de los errores de PostgreSQL y lo que queda escrito en el registro. */
class ErroresBaseDatosTest extends TestCase
{
    use RefreshDatabase, SubeArchivos;

    /** Registra con el canal y el formato de producción (stderr), pero en un archivo temporal. */
    private function registroReal(): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'log');
        $this->temporales[] = $ruta;
        config([
            'logging.default' => 'stderr',
            'logging.channels.stderr.level' => 'debug',
            'logging.channels.stderr.handler_with.stream' => $ruta,
        ]);
        Log::forgetChannel('stderr');

        return $ruta;
    }

    private function leerYCerrar(string $ruta): string
    {
        Log::channel('stderr')->getLogger()->close(); // Windows no borra un archivo abierto

        return file_get_contents($ruta);
    }

    public function test_un_correo_duplicado_en_la_base_no_registra_clave_hash_ni_correo(): void
    {
        $ruta = $this->registroReal();
        $hash = null;
        // Otra petición gana la carrera entre la comprobación del correo y el INSERT.
        Usuario::creating(function (Usuario $usuario) use (&$hash) {
            $hash = $usuario->clave_hash;
            DB::table('usuarios')->insert([
                'correo' => $usuario->correo, 'clave_hash' => 'otro', 'nombre' => 'Otra', 'rol' => 'cliente',
            ]);
        });

        $this->postJson('/api/v1/auth/registro', [
            'correo' => 'carrera@example.com', 'clave' => 'clave-muy-secreta', 'nombre' => 'Carla', 'telefono' => '0991234567',
        ])->assertStatus(409)->assertExactJson(['error' => ['codigo' => 'CONFLICTO', 'mensaje' => 'El registro ya existe.']]);

        $registro = $this->leerYCerrar($ruta);
        $this->assertStringContainsString('SQLSTATE[23505]', $registro);
        $this->assertStringContainsString('usuarios_correo', $registro); // la restricción sí sirve para diagnosticar
        $this->assertNotEmpty($hash);
        foreach ([$hash, substr($hash, 0, 20), 'clave-muy-secreta', 'carrera@example.com'] as $dato) {
            $this->assertStringNotContainsString($dato, $registro);
        }
    }

    public function test_un_fallo_al_guardar_un_archivo_no_registra_su_contenido(): void
    {
        $ruta = $this->registroReal();
        DB::statement('ALTER TABLE archivos ADD CONSTRAINT prueba_tamano CHECK (tamano < 0) NOT VALID');
        $contenido = self::PNG.str_repeat('comprobante', 100_000);

        $this->comoCliente()
            ->enviarMultipart('/api/v1/archivos', ['archivo' => $this->subido($contenido, 'recibo-de-ana.png')])
            ->assertStatus(409)
            ->assertJsonPath('error.codigo', 'RESTRICCION_VIOLADA');

        $registro = $this->leerYCerrar($ruta);
        $this->assertStringContainsString('prueba_tamano', $registro);
        $this->assertLessThan(100_000, strlen($registro));
        $this->assertStringNotContainsString(substr(base64_encode($contenido), 0, 24), $registro);
        // PostgreSQL añade la fila rechazada (nombre y primeros bytes) en DETAIL.
        $this->assertStringNotContainsString('recibo-de-ana', $registro);
        $this->assertStringNotContainsString('89504e47', $registro);
    }

    public function test_el_vencimiento_no_registra_la_fila_rechazada(): void
    {
        $ruta = $this->registroReal();
        $reserva = Reserva::factory()->create(['codigo' => '7391', 'nota' => 'nota-privada', 'vence_en' => now()->subHour()]);
        DB::statement("ALTER TABLE reservas ADD CONSTRAINT prueba_estado CHECK (estado <> 'Vencida')");

        $this->artisan('reservas:vencer')->assertSuccessful();

        $registro = $this->leerYCerrar($ruta);
        $this->assertStringContainsString("No se pudo vencer la reserva {$reserva->id}", $registro);
        $this->assertStringContainsString('prueba_estado', $registro);
        $this->assertStringNotContainsString('nota-privada', $registro);
        $this->assertStringNotContainsString('7391', $registro);
    }

    private function fallaCon(callable $accion, int $estado, string $codigo, string $mensaje): void
    {
        // La transacción propia deja utilizable la de la prueba.
        Route::get('/api/v1/prueba-base', fn () => DB::transaction($accion));

        $this->getJson('/api/v1/prueba-base')
            ->assertStatus($estado)
            ->assertExactJson(['error' => ['codigo' => $codigo, 'mensaje' => $mensaje]]);
    }

    public function test_registro_duplicado_es_conflicto(): void
    {
        $usuario = Usuario::factory()->create();

        $this->fallaCon(
            fn () => Usuario::factory()->create(['correo' => $usuario->correo]),
            409, 'CONFLICTO', 'El registro ya existe.',
        );
    }

    public function test_restriccion_violada_es_conflicto(): void
    {
        $this->fallaCon(
            fn () => Producto::factory()->create(['stock' => -1]),
            409, 'RESTRICCION_VIOLADA', 'La operación viola una regla de datos.',
        );
    }

    public function test_referencia_inexistente_es_conflicto(): void
    {
        $this->fallaCon(
            fn () => Cliente::factory()->create(['usuario_id' => 999999]),
            409, 'REFERENCIA_INVALIDA', 'Un registro relacionado no existe.',
        );
    }

    public function test_modelo_inexistente_es_no_encontrado(): void
    {
        $this->fallaCon(
            fn () => Producto::findOrFail(999999),
            404, 'NO_ENCONTRADO', 'El recurso no existe.',
        );
    }
}
