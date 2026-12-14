<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Lo que hace lento el login en un servidor con poca CPU y la base en otra región. */
class LoginRendimientoTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $clave): void
    {
        $this->postJson('/api/v1/auth/login', ['correo' => 'ana@mitienda.com', 'clave' => $clave]);
    }

    private function costo(string $hash): int
    {
        return password_get_info($hash)['options']['cost'];
    }

    public function test_al_iniciar_sesion_rehace_el_hash_si_cambiaron_las_rondas(): void
    {
        $ana = Usuario::factory()->create(['correo' => 'ana@mitienda.com', 'clave_hash' => Hash::make('secreta1', ['rounds' => 4])]);
        config(['hashing.bcrypt.rounds' => 5]);
        Hash::forgetDrivers(); // el hasher ya creado conserva las rondas anteriores

        $this->login('incorrecta');
        $this->assertSame(4, $this->costo($ana->fresh()->clave_hash), 'Un rechazo no cambia el hash.');

        $this->login('secreta1');
        $hash = $ana->fresh()->clave_hash;
        $this->assertSame(5, $this->costo($hash));
        $this->assertTrue(Hash::check('secreta1', $hash));

        $this->login('secreta1');
        $this->assertSame($hash, $ana->fresh()->clave_hash, 'Con las rondas al día no se vuelve a calcular.');
    }

    public function test_el_login_hace_pocas_consultas(): void
    {
        Usuario::factory()->create(['correo' => 'ana@mitienda.com', 'clave_hash' => Hash::make('secreta1')]);
        $consultas = [];
        DB::listen(function ($q) use (&$consultas) {
            $consultas[] = $q->sql;
        });

        // Las pruebas usan la caché en memoria: aquí no cuentan las del límite de intentos.
        $this->login('incorrecta');
        $this->assertCount(1, $consultas, implode("\n", $consultas)); // buscar el usuario

        $consultas = [];
        $this->login('secreta1');
        // Buscar el usuario, bloquearlo para comprobar que la clave no cambió, crear el token y leer su
        // cliente (clienteId de la respuesta).
        $this->assertCount(4, $consultas, implode("\n", $consultas));
    }

    public function test_postgresql_ejecuta_cada_consulta_en_una_sola_ida_y_vuelta(): void
    {
        // Sin PREPARE/DEALLOCATE aparte: con la base en otra región, cada ida y vuelta cuesta decenas de ms.
        $this->assertTrue(config('database.connections.pgsql.options')[Pgsql::ATTR_DISABLE_PREPARES]);
    }

    public static function rondas(): array
    {
        return [
            'por defecto' => [[], 12],
            'configuradas' => [['BCRYPT_ROUNDS' => '11'], 11],
            'nunca menos de 10' => [['BCRYPT_ROUNDS' => '8'], 10],
            'en las pruebas se permiten menos' => [['APP_ENV' => 'testing', 'BCRYPT_ROUNDS' => '4'], 4],
        ];
    }

    #[DataProvider('rondas')]
    public function test_las_rondas_de_bcrypt_salen_de_bcrypt_rounds_con_un_minimo_de_10(array $variables, int $esperadas): void
    {
        $this->assertSame($esperadas, $this->configuracion('hashing.php', $variables + ['APP_ENV' => 'production'])['bcrypt']['rounds']);
    }

    /** Evalúa un archivo de config/ con esas variables de entorno (las demás, ausentes). */
    private function configuracion(string $archivo, array $variables): array
    {
        $nombres = ['APP_ENV', 'BCRYPT_ROUNDS'];
        $antes = [];
        foreach ($nombres as $nombre) {
            $antes[$nombre] = [$_SERVER[$nombre] ?? null, $_ENV[$nombre] ?? null, getenv($nombre)];
            unset($_SERVER[$nombre], $_ENV[$nombre]);
            putenv($nombre);
            if (isset($variables[$nombre])) {
                $_SERVER[$nombre] = $_ENV[$nombre] = $variables[$nombre];
                putenv("{$nombre}={$variables[$nombre]}");
            }
        }
        try {
            return require config_path($archivo);
        } finally {
            foreach ($antes as $nombre => [$servidor, $entorno, $proceso]) {
                unset($_SERVER[$nombre], $_ENV[$nombre]);
                putenv($nombre);
                if ($servidor !== null) {
                    $_SERVER[$nombre] = $servidor;
                }
                if ($entorno !== null) {
                    $_ENV[$nombre] = $entorno;
                }
                if ($proceso !== false) {
                    putenv("{$nombre}={$proceso}");
                }
            }
        }
    }
}
