<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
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

    // --- límite de intentos ---

    public function test_intento_21_devuelve_429(): void
    {
        $datos = ['correo' => 'nadie@correo.com', 'clave' => 'incorrecta'];
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/v1/auth/login', $datos)->assertUnauthorized();
        }
        $this->postJson('/api/v1/auth/login', $datos)
            ->assertStatus(429)
            ->assertJsonPath('error.codigo', 'DEMASIADOS_INTENTOS')
            ->assertJsonPath('error.mensaje', 'Demasiados intentos. Espera unos minutos.');
    }

    public function test_el_limite_sale_de_la_configuracion_y_se_comparte_con_el_registro(): void
    {
        config(['manodura.limite_intentos_auth' => 2]);

        $this->postJson('/api/v1/auth/login', ['correo' => 'a@b.com', 'clave' => 'x'])->assertUnauthorized();
        $this->postJson('/api/v1/auth/registro', self::REGISTRO)->assertCreated();
        $this->postJson('/api/v1/auth/login', ['correo' => 'a@b.com', 'clave' => 'x'])->assertStatus(429);
        $this->postJson('/api/v1/auth/registro', ['correo' => 'otra@prueba.com'] + self::REGISTRO)->assertStatus(429);
    }

    public function test_el_limite_se_reinicia_a_los_15_minutos(): void
    {
        config(['manodura.limite_intentos_auth' => 1]);
        $datos = ['correo' => 'a@b.com', 'clave' => 'x'];

        $this->postJson('/api/v1/auth/login', $datos)->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', $datos)->assertStatus(429);
        $this->travel(16)->minutes();
        $this->postJson('/api/v1/auth/login', $datos)->assertUnauthorized();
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

    public function test_falsear_x_forwarded_for_no_evade_el_limite(): void
    {
        config(['manodura.limite_intentos_auth' => 3]);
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
}
