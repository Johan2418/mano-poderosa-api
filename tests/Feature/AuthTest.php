<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\PushToken;
use App\Models\Usuario;
use App\Providers\AppServiceProvider;
use App\Services\CuentasServicio;
use Illuminate\Cache\RateLimiter;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const REGISTRO = [
        'nombre' => 'Marta', 'correo' => 'marta@prueba.com', 'clave' => '123456', 'telefono' => '+593 98-765-4321',
    ];

    private function usuarioConClave(string $correo, string $clave, string $rol = 'cliente'): Usuario
    {
        return Usuario::factory()->create(['correo' => $correo, 'clave_hash' => Hash::make($clave), 'rol' => $rol]);
    }

    // --- login ---

    public function test_credenciales_correctas_devuelven_token_y_usuario(): void
    {
        $this->usuarioConClave('admin@mitienda.com', 'secreta1', 'admin');

        $this->postJson('/api/v1/auth/login', ['correo' => 'ADMIN@mitienda.com', 'clave' => 'secreta1'])
            ->assertOk()
            ->assertJsonPath('usuario.correo', 'admin@mitienda.com')
            ->assertJsonPath('usuario.rol', 'admin')
            ->assertJsonPath('usuario.clienteId', null)
            ->assertJsonStructure(['token', 'usuario' => ['id', 'correo', 'nombre', 'rol', 'clienteId']])
            ->assertJsonMissingPath('usuario.clave_hash');
    }

    public function test_login_de_cliente_incluye_su_cliente_id(): void
    {
        $usuario = $this->usuarioConClave('ana@mitienda.com', '123456');
        $cliente = Cliente::factory()->create(['usuario_id' => $usuario->id]);

        $token = $this->postJson('/api/v1/auth/login', ['correo' => 'ana@mitienda.com', 'clave' => '123456'])
            ->assertOk()
            ->assertJsonPath('usuario.clienteId', $cliente->id)
            ->json('token');

        $this->withToken($token)->getJson('/api/v1/auth/yo')
            ->assertOk()
            ->assertJsonPath('usuario.rol', 'cliente')
            ->assertJsonPath('usuario.clienteId', $cliente->id);
    }

    public function test_clave_incorrecta_devuelve_401(): void
    {
        $this->usuarioConClave('ana@mitienda.com', '123456');

        $this->postJson('/api/v1/auth/login', ['correo' => 'ana@mitienda.com', 'clave' => 'mala'])
            ->assertUnauthorized()
            ->assertJsonPath('error.codigo', 'NO_AUTENTICADO')
            ->assertJsonPath('error.mensaje', 'Correo o clave incorrectos.');
    }

    public function test_correo_inexistente_devuelve_401_igual_que_clave_mala(): void
    {
        $this->postJson('/api/v1/auth/login', ['correo' => 'nadie@correo.com', 'clave' => '123456'])
            ->assertUnauthorized()
            ->assertJsonPath('error.mensaje', 'Correo o clave incorrectos.');
    }

    public function test_login_sin_campos_devuelve_400_con_textos_de_node(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(400)
            ->assertJsonPath('error.codigo', 'VALIDACION')
            ->assertJsonFragment(['campo' => 'correo', 'mensaje' => 'El correo es obligatorio.'])
            ->assertJsonFragment(['campo' => 'clave', 'mensaje' => 'La clave es obligatoria.']);
    }

    public function test_yo_sin_token_o_con_token_invalido_devuelve_401(): void
    {
        $this->getJson('/api/v1/auth/yo')
            ->assertUnauthorized()
            ->assertJsonPath('error.codigo', 'NO_AUTENTICADO')
            ->assertJsonPath('error.mensaje', 'Debes iniciar sesión.');

        $this->withToken('basura')->getJson('/api/v1/auth/yo')
            ->assertUnauthorized()
            ->assertJsonPath('error.codigo', 'NO_AUTENTICADO')
            ->assertJsonPath('error.mensaje', 'El token no es válido o expiró.');
    }

    public function test_sin_cabecera_accept_responde_json_401(): void
    {
        $this->get('/api/v1/auth/yo')->assertUnauthorized()->assertJsonPath('error.codigo', 'NO_AUTENTICADO');
    }

    public function test_token_vencido_devuelve_401(): void
    {
        $token = Usuario::factory()->create()->createToken('app')->plainTextToken;
        $this->travel(8)->days();
        $this->withToken($token)->getJson('/api/v1/auth/yo')
            ->assertUnauthorized()
            ->assertJsonPath('error.mensaje', 'El token no es válido o expiró.');
    }

    public function test_token_vigente_a_los_6_dias_sigue_valido(): void
    {
        $token = Usuario::factory()->create()->createToken('app')->plainTextToken;
        $this->travel(6)->days();
        $this->withToken($token)->getJson('/api/v1/auth/yo')->assertOk();
    }

    // --- roles ---

    public function test_roles_permiten_o_prohiben_con_403(): void
    {
        Route::middleware(['auth:sanctum', 'rol:admin'])->get('/api/v1/prueba/admin', fn () => response()->json(['ok' => true]));
        Route::middleware(['auth:sanctum', 'rol:cliente'])->get('/api/v1/prueba/cliente', fn () => response()->json(['ok' => true]));

        $this->comoCliente()->getJson('/api/v1/prueba/admin')
            ->assertForbidden()
            ->assertJsonPath('error.codigo', 'PROHIBIDO')
            ->assertJsonPath('error.mensaje', 'No tienes permiso para esta acción.');
        $this->comoAdmin()->getJson('/api/v1/prueba/cliente')->assertForbidden()->assertJsonPath('error.codigo', 'PROHIBIDO');
        $this->comoAdmin()->getJson('/api/v1/prueba/admin')->assertOk();
        $this->comoCliente()->getJson('/api/v1/prueba/cliente')->assertOk();
    }

    public function test_ruta_con_rol_sin_token_devuelve_401(): void
    {
        Route::middleware(['auth:sanctum', 'rol:admin'])->get('/api/v1/prueba/admin', fn () => response()->json(['ok' => true]));

        $this->getJson('/api/v1/prueba/admin')->assertUnauthorized();
    }

    // --- registro ---

    public function test_registro_crea_usuario_cliente_con_telefono_normalizado(): void
    {
        $res = $this->postJson('/api/v1/auth/registro', self::REGISTRO)
            ->assertCreated()
            ->assertJsonPath('usuario.rol', 'cliente')
            ->assertJsonPath('clienteVinculado', false)
            ->assertJsonStructure(['token', 'usuario' => ['id', 'correo', 'nombre', 'rol', 'clienteId'], 'clienteVinculado']);

        $cliente = Cliente::findOrFail($res->json('usuario.clienteId'));
        $this->assertSame('593987654321', $cliente->telefono);
        $this->assertSame($res->json('usuario.id'), $cliente->usuario_id);

        $this->withToken($res->json('token'))->getJson('/api/v1/auth/yo')->assertOk();
    }

    public function test_registro_guarda_el_correo_en_minusculas(): void
    {
        $this->postJson('/api/v1/auth/registro', ['correo' => 'MARTA@Prueba.com'] + self::REGISTRO)
            ->assertCreated()
            ->assertJsonPath('usuario.correo', 'marta@prueba.com');
    }

    public function test_correo_repetido_devuelve_409_correo_en_uso(): void
    {
        $this->postJson('/api/v1/auth/registro', self::REGISTRO)->assertCreated();

        $this->postJson('/api/v1/auth/registro', ['correo' => 'MARTA@prueba.com', 'telefono' => '0911111111'] + self::REGISTRO)
            ->assertStatus(409)
            ->assertJsonPath('error.codigo', 'CORREO_EN_USO')
            ->assertJsonPath('error.mensaje', 'Ya existe una cuenta con ese correo.');
    }

    public function test_datos_invalidos_devuelven_400_con_detalles(): void
    {
        $res = $this->postJson('/api/v1/auth/registro', ['nombre' => 'X', 'correo' => 'no-es-correo', 'clave' => '1', 'telefono' => '12'])
            ->assertStatus(400)
            ->assertJsonPath('error.codigo', 'VALIDACION')
            ->assertJsonFragment(['campo' => 'nombre', 'mensaje' => 'El nombre es obligatorio.'])
            ->assertJsonFragment(['campo' => 'correo', 'mensaje' => 'Correo no válido.'])
            ->assertJsonFragment(['campo' => 'clave', 'mensaje' => 'La clave debe tener al menos 6 caracteres.'])
            ->assertJsonFragment(['campo' => 'telefono', 'mensaje' => 'El teléfono debe tener al menos 7 dígitos.']);
        $this->assertCount(4, $res->json('error.detalles'));
    }

    public function test_telefono_con_mas_de_15_digitos_es_invalido(): void
    {
        $this->postJson('/api/v1/auth/registro', ['telefono' => '1234567890123456'] + self::REGISTRO)
            ->assertStatus(400)
            ->assertJsonFragment(['campo' => 'telefono', 'mensaje' => 'El teléfono no puede tener más de 15 dígitos.']);
    }

    public function test_registro_sin_campos_devuelve_400(): void
    {
        $this->postJson('/api/v1/auth/registro', [])->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
    }

    public function test_vincula_un_cliente_de_mostrador_con_el_mismo_telefono(): void
    {
        $mostrador = Cliente::factory()->create(['nombre' => 'Don Pepe', 'telefono' => '0995551234']);

        $res = $this->postJson('/api/v1/auth/registro', [
            'nombre' => 'José', 'correo' => 'pepe@prueba.com', 'clave' => '123456', 'telefono' => '099 555 1234',
        ])->assertCreated()
            ->assertJsonPath('clienteVinculado', true)
            ->assertJsonPath('usuario.clienteId', $mostrador->id);

        $this->assertSame($res->json('usuario.id'), $mostrador->fresh()->usuario_id);
        $this->assertSame(1, Cliente::count());
    }

    public function test_el_cliente_vinculado_ve_en_su_cuenta_la_deuda_heredada(): void
    {
        $mostrador = Cliente::factory()->create(['nombre' => 'Don Pepe', 'telefono' => '0995551234']);
        $this->app->make(CuentasServicio::class)->anotar($mostrador->id, 'cargo', 7.5, 'manual', null, 'Fiado previo', null);

        $token = $this->postJson('/api/v1/auth/registro', [
            'nombre' => 'José', 'correo' => 'pepe@prueba.com', 'clave' => '123456', 'telefono' => '099 555 1234',
        ])->assertCreated()->assertJsonPath('clienteVinculado', true)->json('token');

        $cuenta = $this->withToken($token)->getJson('/api/v1/cuenta')->assertOk();
        $this->assertSame($mostrador->id, $cuenta->json('cliente.id'));
        $this->assertSame(7.5, $cuenta->json('deuda'));
        $this->assertSame(['cargo'], array_column($cuenta->json('movimientos'), 'tipo'));
        $this->assertSame('Fiado previo', $cuenta->json('movimientos.0.descripcion'));
    }

    public function test_telefono_ya_vinculado_devuelve_409_telefono_en_uso(): void
    {
        $this->postJson('/api/v1/auth/registro', self::REGISTRO)->assertCreated();

        $this->postJson('/api/v1/auth/registro', ['correo' => 'otra@prueba.com'] + self::REGISTRO)
            ->assertStatus(409)
            ->assertJsonPath('error.codigo', 'TELEFONO_EN_USO')
            ->assertJsonPath('error.mensaje', 'Ese teléfono ya está vinculado a otra cuenta.');
        $this->assertSame(1, Usuario::count());
    }

    public function test_la_clave_conserva_sus_espacios(): void
    {
        $this->postJson('/api/v1/auth/registro', [
            'nombre' => 'Eva', 'correo' => 'eva@correo.com', 'clave' => ' 123456 ', 'telefono' => '0991112223',
        ])->assertCreated();
        $this->postJson('/api/v1/auth/login', ['correo' => 'eva@correo.com', 'clave' => '123456'])->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['correo' => 'eva@correo.com', 'clave' => ' 123456 '])->assertOk();
    }

    public function test_nombre_y_correo_se_recortan(): void
    {
        $this->postJson('/api/v1/auth/registro', ['nombre' => '  Marta  ', 'correo' => ' marta@prueba.com '] + self::REGISTRO)
            ->assertCreated()
            ->assertJsonPath('usuario.nombre', 'Marta')
            ->assertJsonPath('usuario.correo', 'marta@prueba.com');
    }

    // --- correcciones de revisión ---

    /** Cuenta las operaciones bcrypt (make y check) que ocurren mientras corre $accion. */
    private function contarOperacionesBcrypt(callable $accion): array
    {
        $contador = new class($this->app) extends HashManager
        {
            public array $llamadas = ['make' => 0, 'check' => 0];

            /** @var list<int> Costo de cada hash comprobado. */
            public array $costos = [];

            public function make($value, array $options = [])
            {
                $this->llamadas['make']++;

                return parent::make($value, $options);
            }

            public function check($value, $hashedValue, array $options = [])
            {
                $this->llamadas['check']++;
                $this->costos[] = password_get_info($hashedValue)['options']['cost'] ?? 0;

                return parent::check($value, $hashedValue, $options);
            }
        };
        $this->app->instance('hash', $contador);
        Hash::clearResolvedInstance('hash');
        $accion();
        $this->ultimosCostos = $contador->costos;

        return $contador->llamadas;
    }

    /** @var list<int> */
    private array $ultimosCostos = [];

    public function test_login_hace_una_sola_operacion_bcrypt_exista_o_no_el_correo(): void
    {
        $this->usuarioConClave('ana@mitienda.com', '123456');

        $inexistente = $this->contarOperacionesBcrypt(fn () => $this
            ->postJson('/api/v1/auth/login', ['correo' => 'nadie@correo.com', 'clave' => '123456'])->assertUnauthorized());
        $this->assertSame(['make' => 0, 'check' => 1], $inexistente);
        $costoInexistente = $this->ultimosCostos;

        $existente = $this->contarOperacionesBcrypt(fn () => $this
            ->postJson('/api/v1/auth/login', ['correo' => 'ana@mitienda.com', 'clave' => 'mala'])->assertUnauthorized());
        $this->assertSame(['make' => 0, 'check' => 1], $existente);
        // La misma operación con el mismo costo: el tiempo no revela si la cuenta existe.
        $this->assertSame($this->ultimosCostos, $costoInexistente);
    }

    public function test_el_correo_inexistente_cuesta_lo_mismo_que_una_cuenta_con_las_rondas_configuradas(): void
    {
        config(['hashing.bcrypt.rounds' => 10]);
        Hash::forgetDrivers();
        $this->usuarioConClave('ana@mitienda.com', '123456'); // costo 10

        foreach (['nadie@correo.com', 'ana@mitienda.com'] as $correo) {
            $operaciones = $this->contarOperacionesBcrypt(fn () => $this
                ->postJson('/api/v1/auth/login', ['correo' => $correo, 'clave' => 'mala'])->assertUnauthorized());
            $this->assertSame(['make' => 0, 'check' => 1], $operaciones, $correo);
            $this->assertSame([10], $this->ultimosCostos, $correo);
        }
    }

    public function test_con_un_costo_sin_hash_ficticio_calcula_uno_del_mismo_costo(): void
    {
        config(['hashing.bcrypt.rounds' => 5]);

        $operaciones = $this->contarOperacionesBcrypt(fn () => $this
            ->postJson('/api/v1/auth/login', ['correo' => 'nadie@correo.com', 'clave' => 'mala'])->assertUnauthorized());

        $this->assertSame(['make' => 1, 'check' => 0], $operaciones);
    }

    #[DataProvider('valoresNoTexto')]
    public function test_registro_con_tipos_no_texto_devuelve_400(string $campo, mixed $valor): void
    {
        $this->postJson('/api/v1/auth/registro', [$campo => $valor] + self::REGISTRO)
            ->assertStatus(400)
            ->assertJsonPath('error.codigo', 'VALIDACION')
            ->assertJsonFragment(['campo' => $campo]);
    }

    #[DataProvider('valoresNoTextoLogin')]
    public function test_login_con_tipos_no_texto_devuelve_400(string $campo, mixed $valor): void
    {
        $this->postJson('/api/v1/auth/login', [$campo => $valor] + ['correo' => 'a@b.com', 'clave' => 'x'])
            ->assertStatus(400)
            ->assertJsonPath('error.codigo', 'VALIDACION');
    }

    public static function valoresNoTextoLogin(): array
    {
        return array_filter(self::valoresNoTexto(), fn ($caso) => in_array($caso[0], ['correo', 'clave'], true));
    }

    public static function valoresNoTexto(): array
    {
        $casos = [];
        foreach (['nombre', 'correo', 'clave', 'telefono'] as $campo) {
            $casos["$campo array"] = [$campo, ['x']];
            $casos["$campo objeto"] = [$campo, ['a' => 'b']];
            $casos["$campo número"] = [$campo, 123456789];
            $casos["$campo booleano"] = [$campo, true];
        }

        return $casos;
    }

    public function test_token_con_id_desbordado_devuelve_401(): void
    {
        $this->withToken('99999999999999999999999|abc')->getJson('/api/v1/auth/yo')
            ->assertUnauthorized()
            ->assertJsonPath('error.codigo', 'NO_AUTENTICADO');
    }

    public function test_registro_ignora_el_rol_enviado(): void
    {
        $this->postJson('/api/v1/auth/registro', ['rol' => 'admin'] + self::REGISTRO)
            ->assertCreated()
            ->assertJsonPath('usuario.rol', 'cliente');
        $this->assertSame(0, Usuario::where('rol', 'admin')->count());
    }

    // --- caracteres nulos ---

    public function test_login_con_nul_responde_igual_exista_o_no_el_correo(): void
    {
        $this->usuarioConClave('ana@mitienda.com', '123456');

        $conocido = $this->postJson('/api/v1/auth/login', ['correo' => 'ana@mitienda.com', 'clave' => "ab\0cd"]);
        $desconocido = $this->postJson('/api/v1/auth/login', ['correo' => 'nadie@correo.com', 'clave' => "ab\0cd"]);

        $conocido->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION')
            ->assertJsonPath('error.detalles.0', ['campo' => 'clave', 'mensaje' => 'Contiene caracteres no permitidos.']);
        $this->assertSame($conocido->getContent(), $desconocido->getContent());
        $this->assertSame(400, $desconocido->status());
    }

    public function test_registro_con_nul_en_clave_o_nombre_devuelve_400(): void
    {
        $this->postJson('/api/v1/auth/registro', ['clave' => "ab\0cdef"] + self::REGISTRO)
            ->assertStatus(400)->assertJsonFragment(['campo' => 'clave', 'mensaje' => 'Contiene caracteres no permitidos.']);
        $this->postJson('/api/v1/auth/registro', ['nombre' => "Mar\0ta"] + self::REGISTRO)
            ->assertStatus(400)->assertJsonFragment(['campo' => 'nombre', 'mensaje' => 'Contiene caracteres no permitidos.']);
        $this->assertSame(0, Usuario::count());
    }

    public function test_nul_anidado_en_valor_o_clave_y_en_query_devuelve_400(): void
    {
        $this->postJson('/api/v1/auth/login', ['correo' => 'a@b.com', 'clave' => 'x', 'extra' => ['a' => ['b' => "x\0"]]])
            ->assertStatus(400)->assertJsonFragment(['campo' => 'extra.a.b']);
        $this->postJson('/api/v1/auth/login', ['correo' => 'a@b.com', 'clave' => 'x', "ra\0ro" => 1])
            ->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
        $this->getJson('/api/v1/auth/yo?filtro=a%00b')
            ->assertStatus(400)->assertJsonFragment(['campo' => 'filtro']);
        $this->getJson('/api/v1/auth/yo?f[]=a%00b')
            ->assertStatus(400)->assertJsonFragment(['campo' => 'f.0']);
    }

    public function test_nul_en_campo_de_texto_multipart_devuelve_400_pero_no_se_inspeccionan_archivos(): void
    {
        $this->call('POST', '/api/v1/auth/login', ['correo' => 'a@b.com', 'clave' => "x\0"])
            ->assertStatus(400)->assertJsonFragment(['campo' => 'clave']);

        $archivo = UploadedFile::fake()->createWithContent('a.bin', "bin\0ario");
        $this->call('POST', '/api/v1/auth/login', ['correo' => 'a@b.com', 'clave' => 'x'], [], ['adjunto' => $archivo])
            ->assertUnauthorized();
    }

    public function test_clave_de_5000_caracteres_responde_igual_en_ambos_caminos(): void
    {
        $this->usuarioConClave('ana@mitienda.com', '123456');
        $larga = str_repeat('a', 5000);

        $conocido = $this->postJson('/api/v1/auth/login', ['correo' => 'ana@mitienda.com', 'clave' => $larga]);
        $desconocido = $this->postJson('/api/v1/auth/login', ['correo' => 'nadie@correo.com', 'clave' => $larga]);

        $this->assertSame($conocido->status(), $desconocido->status());
        $this->assertSame($conocido->getContent(), $desconocido->getContent());
        $this->assertSame(401, $conocido->status());
    }

    // --- cerrar sesión ---

    /** Cierra la sesión del token indicado, sin recordar al usuario de la petición anterior. */
    private function cerrarSesion(?string $token, array $cuerpo = []): TestResponse
    {
        Auth::forgetGuards();
        $respuesta = $this->withToken((string) $token)->postJson('/api/v1/auth/logout', $cuerpo);
        Auth::forgetGuards();

        return $respuesta;
    }

    public function test_cerrar_sesion_borra_solo_el_token_actual(): void
    {
        $usuario = $this->usuarioConClave('ana@mitienda.com', '123456');
        [$actual, $otro] = [$usuario->createToken('app')->plainTextToken, $usuario->createToken('app')->plainTextToken];
        PushToken::create(['usuario_id' => $usuario->id, 'token' => 'ExponentPushToken[ana]']);

        $this->assertSame('', $this->cerrarSesion($actual)->assertNoContent()->getContent());

        $this->withToken($actual)->getJson('/api/v1/auth/yo')->assertUnauthorized()->assertJsonPath('error.codigo', 'NO_AUTENTICADO');
        $this->cerrarSesion($actual)->assertUnauthorized();
        $this->withToken($otro)->getJson('/api/v1/auth/yo')->assertOk();
        // Sin pushToken no se toca ningún registro de avisos.
        $this->assertSame(1, PushToken::count());
    }

    public function test_cerrar_sesion_quita_el_push_token_propio_indicado(): void
    {
        $usuario = $this->usuarioConClave('ana@mitienda.com', '123456');
        foreach (['ExponentPushToken[este]', 'ExponentPushToken[tablet]'] as $push) {
            PushToken::create(['usuario_id' => $usuario->id, 'token' => $push]);
        }

        $this->cerrarSesion($usuario->createToken('app')->plainTextToken, ['pushToken' => 'ExponentPushToken[este]'])->assertNoContent();

        $this->assertSame(['ExponentPushToken[tablet]'], PushToken::pluck('token')->all());
    }

    public function test_cerrar_sesion_no_falla_ni_borra_un_push_token_ajeno_o_inexistente(): void
    {
        $usuario = $this->usuarioConClave('ana@mitienda.com', '123456');
        PushToken::create(['usuario_id' => Usuario::factory()->create()->id, 'token' => 'ExponentPushToken[ajeno]']);

        foreach (['ExponentPushToken[ajeno]', 'ExponentPushToken[nadie]', null, ''] as $push) {
            $token = $usuario->createToken('app')->plainTextToken;
            $this->cerrarSesion($token, ['pushToken' => $push])->assertNoContent();
        }
        $this->assertSame(1, PushToken::count());
        $this->assertSame(0, $usuario->tokens()->count());
    }

    public function test_cerrar_sesion_valida_el_push_token_y_exige_sesion(): void
    {
        $usuario = $this->usuarioConClave('ana@mitienda.com', '123456');
        $token = $usuario->createToken('app')->plainTextToken;

        foreach ([['x'], 5, true, str_repeat('a', 301), 'no-es-de-expo', 'ExponentPushToken[]'] as $malo) {
            $this->cerrarSesion($token, ['pushToken' => $malo])
                ->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION')->assertJsonPath('error.detalles.0.campo', 'pushToken');
        }
        $this->cerrarSesion($token, ['pushToken' => 'no-es-de-expo'])->assertJsonPath(
            'error.detalles.0.mensaje', 'El token de notificaciones no tiene el formato de Expo (ExponentPushToken[...]).',
        );
        $this->assertSame(1, $usuario->tokens()->count());

        $this->flushHeaders()->postJson('/api/v1/auth/logout')->assertUnauthorized()->assertJsonPath('error.codigo', 'NO_AUTENTICADO');
    }

    // --- límite de intentos ---

    private function intentarLogin(string $correo, string $clave = 'incorrecta', string $ip = '203.0.113.9'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/v1/auth/login', compact('correo', 'clave'));
    }

    public function test_el_intento_fallido_11_con_el_mismo_correo_devuelve_429(): void
    {
        $this->usuarioConClave('ana@mitienda.com', 'secreta1');
        for ($i = 0; $i < 10; $i++) {
            $this->intentarLogin('ana@mitienda.com')->assertUnauthorized();
        }
        // Ni siquiera la clave correcta: el límite corta antes de comprobarla.
        $this->intentarLogin('ana@mitienda.com', 'secreta1')
            ->assertStatus(429)
            ->assertHeader('X-RateLimit-Remaining', 0)
            ->assertJsonPath('error.codigo', 'DEMASIADOS_INTENTOS')
            ->assertJsonPath('error.mensaje', 'Demasiados intentos. Espera unos minutos.');

        $this->assertEqualsWithDelta(900, (int) $this->intentarLogin('ana@mitienda.com')->headers->get('Retry-After'), 5);

        // En la misma red, otra cuenta sigue entrando; y la misma cuenta, desde otra red.
        $this->intentarLogin('otro@mitienda.com')->assertUnauthorized();
        $this->intentarLogin('ana@mitienda.com', 'secreta1', '198.51.100.7')->assertOk();
    }

    public function test_un_aula_de_40_personas_con_la_misma_ip_puede_registrarse_y_entrar(): void
    {
        for ($i = 10; $i < 50; $i++) {
            $correo = "persona{$i}@prueba.com";
            $this->postJson('/api/v1/auth/registro', ['correo' => $correo, 'telefono' => "09900000{$i}"] + self::REGISTRO)->assertCreated();
            $this->intentarLogin($correo, 'equivocada', '127.0.0.1')->assertUnauthorized();
            $this->intentarLogin($correo, self::REGISTRO['clave'], '127.0.0.1')->assertOk();
        }
    }

    public function test_un_login_correcto_no_gasta_el_cupo_del_correo(): void
    {
        config(['manodura.limite_intentos_correo' => 2]);
        $this->usuarioConClave('ana@mitienda.com', 'secreta1');

        for ($i = 0; $i < 5; $i++) {
            $this->intentarLogin('ana@mitienda.com', 'secreta1')->assertOk();
        }
        $this->intentarLogin('ana@mitienda.com')->assertUnauthorized();
        // Tampoco lo devuelve: entrar bien no reinicia los fallos.
        $this->intentarLogin('ana@mitienda.com', 'secreta1')->assertOk();
        $this->intentarLogin('ana@mitienda.com')->assertUnauthorized();
        $this->intentarLogin('ana@mitienda.com')->assertStatus(429);
    }

    public function test_mayusculas_y_espacios_no_dan_un_cupo_nuevo(): void
    {
        config(['manodura.limite_intentos_correo' => 2]);

        $this->intentarLogin('ana@mitienda.com')->assertUnauthorized();
        $this->intentarLogin(' ANA@MiTienda.com ')->assertUnauthorized();
        $this->intentarLogin('Ana@mitienda.com')->assertStatus(429);
    }

    public function test_el_limite_por_ip_suma_login_y_registro_de_cualquier_correo(): void
    {
        config(['manodura.limite_intentos_ip' => 3]);

        $this->intentarLogin('a@b.com')->assertUnauthorized();
        $this->postJson('/api/v1/auth/registro', self::REGISTRO)->assertCreated();
        $this->intentarLogin(self::REGISTRO['correo'], self::REGISTRO['clave'])->assertOk();
        $this->intentarLogin('c@d.com')->assertStatus(429);
        $this->postJson('/api/v1/auth/registro', ['correo' => 'otra@prueba.com'] + self::REGISTRO)->assertStatus(429);
        $this->intentarLogin('c@d.com', ip: '198.51.100.7')->assertUnauthorized();
    }

    public function test_el_registro_rechazado_gasta_el_cupo_del_correo_pero_un_formulario_invalido_no(): void
    {
        config(['manodura.limite_intentos_correo' => 2]);
        $this->usuarioConClave(self::REGISTRO['correo'], 'secreta1');

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/registro', ['clave' => '1'] + self::REGISTRO)->assertStatus(400);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/v1/auth/registro', self::REGISTRO)->assertStatus(409);
        }
        $this->postJson('/api/v1/auth/registro', self::REGISTRO)->assertStatus(429);
    }

    public function test_sin_un_correo_de_texto_solo_cuenta_el_limite_por_ip(): void
    {
        config(['manodura.limite_intentos_correo' => 1, 'manodura.limite_intentos_ip' => 12]);

        foreach ([[], ['correo' => null], ['correo' => ''], ['correo' => ['x']], ['correo' => ['a' => 'b']], ['correo' => 5]] as $cuerpo) {
            foreach (['login', 'registro'] as $ruta) {
                $this->postJson("/api/v1/auth/{$ruta}", $cuerpo + ['clave' => 'x'])
                    ->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');
            }
        }
        $this->postJson('/api/v1/auth/login', [])->assertStatus(429);
    }

    public function test_la_cache_no_guarda_el_correo_ni_la_ip_en_claro(): void
    {
        // Como en producción: el limitador guarda en la tabla "cache".
        $this->app->instance(RateLimiter::class, new RateLimiter(Cache::store('database')));
        Facade::clearResolvedInstance(RateLimiter::class);
        (new AppServiceProvider($this->app))->boot();

        $this->intentarLogin('ana@mitienda.com')->assertUnauthorized();

        $claves = DB::table('cache')->pluck('key');
        $this->assertCount(4, $claves); // contador y vencimiento de cada nivel
        $this->assertStringNotContainsString('ana@', $claves->implode(' '));
        $this->assertStringNotContainsString('203.0.113.9', $claves->implode(' '));
    }

    public function test_los_limites_se_reinician_a_los_15_minutos(): void
    {
        config(['manodura.limite_intentos_correo' => 1]);

        $this->intentarLogin('a@b.com')->assertUnauthorized();
        $this->intentarLogin('a@b.com')->assertStatus(429);
        $this->travel(16)->minutes();
        $this->intentarLogin('a@b.com')->assertUnauthorized();

        config(['manodura.limite_intentos_ip' => 1]);
        $this->intentarLogin('c@d.com')->assertStatus(429);
        $this->travel(16)->minutes();
        $this->intentarLogin('c@d.com')->assertUnauthorized();
    }

    public function test_la_ip_sale_de_la_ultima_entrada_de_x_forwarded_for(): void
    {
        Route::get('/api/v1/prueba/ip', fn (Request $r) => response()->json(['ip' => $r->ip()]));
        $proxy = ['REMOTE_ADDR' => '10.0.0.1'];

        // Un proxy delante: manda la entrada que él añadió, no lo que falsea el cliente.
        $this->withServerVariables($proxy)->withHeader('X-Forwarded-For', '6.6.6.6, 203.0.113.9')
            ->getJson('/api/v1/prueba/ip')->assertJsonPath('ip', '203.0.113.9');
        // Sin cabecera: se usa la IP del par directo.
        $this->withServerVariables($proxy)->withoutHeader('X-Forwarded-For')->getJson('/api/v1/prueba/ip')->assertJsonPath('ip', '10.0.0.1');
    }

    /** Con más de un proxy la IP es la del último: el límite sería compartido, pero nunca falsificable. */
    public function test_con_dos_proxies_el_cliente_tampoco_controla_la_ip(): void
    {
        Route::get('/api/v1/prueba/ip', fn (Request $r) => response()->json(['ip' => $r->ip()]));

        foreach (['6.6.6.6', '7.7.7.7, 10.0.0.9'] as $falsa) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
                ->withHeader('X-Forwarded-For', "{$falsa}, 203.0.113.9, 172.70.1.1")
                ->getJson('/api/v1/prueba/ip')->assertJsonPath('ip', '172.70.1.1');
        }
    }

    public function test_falsear_x_forwarded_for_no_evade_el_limite(): void
    {
        config(['manodura.limite_intentos_ip' => 3]);
        $datos = ['correo' => 'a@b.com', 'clave' => 'x'];
        $desdeProxy = fn (string $xff) => $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->withHeader('X-Forwarded-For', $xff)
            ->postJson('/api/v1/auth/login', $datos);

        // El proxy añade a la derecha la IP real (203.0.113.9); lo de la izquierda lo inventa el cliente.
        foreach (['1.1.1.1', '2.2.2.2', '3.3.3.3'] as $falsa) {
            $desdeProxy("$falsa, 203.0.113.9")->assertUnauthorized();
        }
        $desdeProxy('4.4.4.4, 203.0.113.9')->assertStatus(429);
        // Otro cliente real detrás del mismo proxy no se ve afectado.
        $desdeProxy('4.4.4.4, 203.0.113.77')->assertUnauthorized();
    }

    public function test_los_tokens_vencidos_se_borran_a_diario(): void
    {
        $usuario = $this->usuarioConClave('a@b.com', 'secreta1');
        // Duran 7 días y se borran 24 horas después de vencer.
        foreach (['vigente' => 6, 'reciente' => 7.5, 'viejo' => 8.5] as $nombre => $dias) {
            $usuario->createToken($nombre)->accessToken->forceFill(['created_at' => now()->subHours((int) ($dias * 24))])->save();
        }

        $evento = collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains((string) $e->command, 'sanctum:prune-expired'));
        $this->assertNotNull($evento, 'La limpieza de tokens no está programada.');
        $this->assertSame('0 0 * * *', $evento->expression);
        $this->assertStringContainsString('--hours=24', $evento->command);

        $this->artisan('sanctum:prune-expired --hours=24')->assertSuccessful();
        $this->assertEqualsCanonicalizing(['vigente', 'reciente'], $usuario->tokens()->pluck('name')->all());
    }
}
