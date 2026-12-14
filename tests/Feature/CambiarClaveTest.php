<?php

namespace Tests\Feature;

use App\Models\PushToken;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CambiarClaveTest extends TestCase
{
    use RefreshDatabase;

    private const RUTA = '/api/v1/auth/clave';

    private const IP = '203.0.113.9';

    private Usuario $ana;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ana = Usuario::factory()->create(['correo' => 'ana@mitienda.com', 'clave_hash' => Hash::make('secreta1')]);
        $this->token = $this->ana->createToken('app')->plainTextToken;
    }

    private function cambiar(array $cuerpo, ?string $token = null, string $ip = self::IP): TestResponse
    {
        Auth::forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withToken($token ?? $this->token)->postJson(self::RUTA, $cuerpo);
    }

    private function login(string $clave, string $ip = self::IP): TestResponse
    {
        Auth::forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withoutToken()
            ->postJson('/api/v1/auth/login', ['correo' => 'ana@mitienda.com', 'clave' => $clave]);
    }

    public function test_cambia_la_clave_y_responde_204(): void
    {
        $this->cambiar(['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave'])->assertNoContent();

        $this->login('secreta1')->assertUnauthorized();
        $this->login('nueva-clave')->assertOk();
    }

    public function test_revoca_las_otras_sesiones_y_conserva_la_actual(): void
    {
        $otro = $this->ana->createToken('app')->plainTextToken;
        $ajeno = Usuario::factory()->create()->createToken('app')->plainTextToken;

        $this->cambiar(['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave'])->assertNoContent();

        $this->assertSame(1, $this->ana->tokens()->count());
        foreach ([[$this->token, 200], [$otro, 401], [$ajeno, 200]] as [$token, $estado]) {
            Auth::forgetGuards();
            $this->withToken($token)->getJson('/api/v1/auth/yo')->assertStatus($estado);
        }
    }

    private function pushTokens(Usuario $usuario, array $tokens): void
    {
        foreach ($tokens as $token) {
            PushToken::create(['usuario_id' => $usuario->id, 'token' => $token]);
        }
    }

    public function test_quita_los_avisos_de_los_demas_dispositivos_y_conserva_el_indicado(): void
    {
        $this->pushTokens($this->ana, ['ExponentPushToken[este]', 'ExponentPushToken[robado]', 'ExponentPushToken[viejo]']);
        $beto = Usuario::factory()->create();
        $this->pushTokens($beto, ['ExponentPushToken[beto]']);

        $this->cambiar(['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave', 'pushToken' => 'ExponentPushToken[este]'])->assertNoContent();

        $this->assertSame(['ExponentPushToken[este]'], PushToken::where('usuario_id', $this->ana->id)->pluck('token')->all());
        $this->assertSame(1, PushToken::where('usuario_id', $beto->id)->count());
    }

    public function test_sin_push_token_o_con_uno_ajeno_quita_todos_los_propios(): void
    {
        $beto = Usuario::factory()->create();
        $this->pushTokens($beto, ['ExponentPushToken[beto]']);

        foreach ([null, 'ExponentPushToken[beto]', 'ExponentPushToken[inexistente]'] as $i => $pushToken) {
            $this->pushTokens($this->ana, ["ExponentPushToken[ana-$i]"]);
            $clave = $i === 0 ? 'secreta1' : "nueva-clave-$i";
            $cuerpo = ['claveActual' => $clave, 'claveNueva' => 'nueva-clave-'.($i + 1)] + ($pushToken ? ['pushToken' => $pushToken] : []);

            $this->cambiar($cuerpo)->assertNoContent();

            $this->assertSame(0, PushToken::where('usuario_id', $this->ana->id)->count(), (string) $pushToken);
            $this->assertSame(1, PushToken::where('usuario_id', $beto->id)->count());
        }
    }

    public function test_la_clave_actual_incorrecta_no_quita_avisos(): void
    {
        $this->pushTokens($this->ana, ['ExponentPushToken[este]', 'ExponentPushToken[otro]']);

        $this->cambiar(['claveActual' => 'mala', 'claveNueva' => 'nueva-clave', 'pushToken' => 'ExponentPushToken[este]'])->assertStatus(400);

        $this->assertSame(2, PushToken::where('usuario_id', $this->ana->id)->count());
    }

    public function test_tambien_la_cambia_un_administrador(): void
    {
        $admin = Usuario::factory()->admin()->create(['clave_hash' => Hash::make('admin-123')]);

        $this->cambiar(['claveActual' => 'admin-123', 'claveNueva' => 'admin-456'], $admin->createToken('app')->plainTextToken)
            ->assertNoContent();
        $this->assertTrue(Hash::check('admin-456', $admin->fresh()->clave_hash));
    }

    public function test_la_clave_actual_incorrecta_devuelve_400_en_su_campo_y_no_cambia_nada(): void
    {
        $otro = $this->ana->createToken('app');

        $this->cambiar(['claveActual' => 'equivocada', 'claveNueva' => 'nueva-clave'])
            ->assertStatus(400)
            ->assertJsonPath('error.codigo', 'VALIDACION')
            ->assertJsonPath('error.detalles', [['campo' => 'claveActual', 'mensaje' => 'La clave actual no es correcta.']]);

        $this->assertTrue(Hash::check('secreta1', $this->ana->fresh()->clave_hash));
        $this->assertSame(2, $this->ana->tokens()->count());
        $this->assertNotNull($otro->accessToken->fresh());
    }

    public function test_la_clave_conserva_sus_espacios(): void
    {
        $this->ana->update(['clave_hash' => Hash::make(' con espacios ')]);

        $this->cambiar(['claveActual' => 'con espacios', 'claveNueva' => 'nueva-clave'])->assertStatus(400);
        $this->cambiar(['claveActual' => ' con espacios ', 'claveNueva' => '  nueva  '])->assertNoContent();

        $this->assertTrue(Hash::check('  nueva  ', $this->ana->fresh()->clave_hash));
    }

    public static function cuerposInvalidos(): array
    {
        return [
            'sin campos' => [[], 'claveActual', 'La clave actual es obligatoria.'],
            'sin clave nueva' => [['claveActual' => 'secreta1'], 'claveNueva', 'La clave debe tener al menos 6 caracteres.'],
            'clave nueva corta' => [['claveActual' => 'secreta1', 'claveNueva' => '12345'], 'claveNueva', 'La clave debe tener al menos 6 caracteres.'],
            'clave nueva larga' => [['claveActual' => 'secreta1', 'claveNueva' => str_repeat('a', 201)], 'claveNueva', 'La clave no puede superar 200 caracteres.'],
            'clave nueva número' => [['claveActual' => 'secreta1', 'claveNueva' => 123456], 'claveNueva', 'La clave debe tener al menos 6 caracteres.'],
            'clave actual lista' => [['claveActual' => ['secreta1'], 'claveNueva' => 'nueva-clave'], 'claveActual', 'La clave actual es obligatoria.'],
            'clave actual larga' => [['claveActual' => str_repeat('a', 201), 'claveNueva' => 'nueva-clave'], 'claveActual', 'La clave actual no puede superar 200 caracteres.'],
            'push token lista' => [['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave', 'pushToken' => ['x']], 'pushToken', 'El token de notificaciones debe ser un texto.'],
            'push token sin formato' => [['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave', 'pushToken' => 'fcm:abcdefghijklmnop'], 'pushToken', 'El token de notificaciones no tiene el formato de Expo (ExponentPushToken[...]).'],
            'push token largo' => [['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave', 'pushToken' => str_repeat('a', 301)], 'pushToken', 'El token de notificaciones no puede superar 300 caracteres.'],
            'igual a la actual' => [['claveActual' => 'secreta1', 'claveNueva' => 'secreta1'], 'claveNueva', 'La clave nueva debe ser distinta de la actual.'],
        ];
    }

    #[DataProvider('cuerposInvalidos')]
    public function test_datos_invalidos_devuelven_400_con_detalles(array $cuerpo, string $campo, string $mensaje): void
    {
        $respuesta = $this->cambiar($cuerpo)->assertStatus(400)->assertJsonPath('error.codigo', 'VALIDACION');

        $this->assertContains(['campo' => $campo, 'mensaje' => $mensaje], $respuesta->json('error.detalles'));
        $this->assertTrue(Hash::check('secreta1', $this->ana->fresh()->clave_hash));
    }

    public function test_exige_sesion(): void
    {
        $this->withoutToken()->postJson(self::RUTA, ['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave'])
            ->assertUnauthorized()->assertJsonPath('error.codigo', 'NO_AUTENTICADO');
    }

    // --- límite de intentos ---

    public function test_los_rechazos_usan_el_limite_por_correo_e_ip(): void
    {
        config(['manodura.limite_intentos_correo' => 2]);

        // Ni un formulario inválido ni un cambio correcto gastan el cupo.
        $this->cambiar(['claveActual' => 'secreta1'])->assertStatus(400);
        $this->cambiar(['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave'])->assertNoContent();
        $this->cambiar(['claveActual' => 'nueva-clave', 'claveNueva' => 'secreta1'])->assertNoContent();

        $this->cambiar(['claveActual' => 'mala-1', 'claveNueva' => 'nueva-clave'])->assertStatus(400);
        // El cuerpo no elige el correo del límite.
        $this->cambiar(['claveActual' => 'mala-2', 'claveNueva' => 'nueva-clave', 'correo' => 'otro@mitienda.com'])->assertStatus(400);
        $this->cambiar(['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave'])
            ->assertStatus(429)->assertJsonPath('error.codigo', 'DEMASIADOS_INTENTOS');

        // El cupo es el mismo que el del inicio de sesión con ese correo; desde otra red sigue libre.
        $this->login('secreta1')->assertStatus(429);
        $this->cambiar(['claveActual' => 'secreta1', 'claveNueva' => 'nueva-clave'], ip: '198.51.100.7')->assertNoContent();
    }
}
