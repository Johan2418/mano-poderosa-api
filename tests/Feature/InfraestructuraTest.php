<?php

namespace Tests\Feature;

use App\Exceptions\ErrorApp;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class InfraestructuraTest extends TestCase
{
    public function test_salud_verifica_la_base(): void
    {
        $this->getJson('/salud')
            ->assertOk()
            ->assertJsonPath('estado', 'ok')
            ->assertJsonPath('baseDatos', 'ok');
    }

    public function test_ruta_inexistente(): void
    {
        $this->getJson('/api/v1/nada')
            ->assertNotFound()
            ->assertJsonPath('error.codigo', 'RUTA_NO_ENCONTRADA');
    }

    public function test_json_mal_formado(): void
    {
        $this->call('POST', '/api/v1/nada', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{mal')
            ->assertStatus(400)
            ->assertJsonPath('error.codigo', 'JSON_INVALIDO');
    }

    public function test_un_json_escalar_es_un_error_de_validacion(): void
    {
        foreach (['5', '"texto"', 'null'] as $cuerpo) {
            $this->call('POST', '/api/v1/auth/login', [], [], [], ['CONTENT_TYPE' => 'application/json'], $cuerpo)
                ->assertStatus(400)
                ->assertJsonPath('error.codigo', 'VALIDACION');
        }
    }

    public function test_cuerpo_demasiado_grande(): void
    {
        $cuerpo = json_encode(['relleno' => str_repeat('a', 101 * 1024)]);

        $this->call('POST', '/api/v1/nada', [], [], [], ['CONTENT_TYPE' => 'application/json'], $cuerpo)
            ->assertStatus(413)
            ->assertJsonPath('error.codigo', 'CUERPO_DEMASIADO_GRANDE');
    }

    public function test_los_rechazos_tempranos_llevan_la_cabecera_cors(): void
    {
        $json = ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'https://app.example.com'];
        $casos = [
            [400, 'JSON_INVALIDO', '{mal', []],
            [400, 'VALIDACION', '{"correo":"a\\u0000"}', []],
            [413, 'CUERPO_DEMASIADO_GRANDE', json_encode(['relleno' => str_repeat('a', 101 * 1024)]), []],
            // Más que post_max_size: el límite de JSON se comprueba antes que el de archivos.
            [413, 'CUERPO_DEMASIADO_GRANDE', json_encode(['relleno' => str_repeat('a', 101 * 1024)]), ['CONTENT_LENGTH' => PHP_INT_MAX]],
        ];

        foreach ($casos as [$estado, $codigo, $cuerpo, $servidor]) {
            $this->call('POST', '/api/v1/auth/login', [], [], [], $json + $servidor, $cuerpo)
                ->assertStatus($estado)
                ->assertJsonPath('error.codigo', $codigo)
                ->assertHeader('Access-Control-Allow-Origin', '*');
        }
    }

    public function test_salud_lleva_la_cabecera_cors(): void
    {
        $this->getJson('/salud', ['Origin' => 'https://app.example.com'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_sanctum_no_publica_su_ruta_de_cookies(): void
    {
        $this->getJson('/sanctum/csrf-cookie')
            ->assertNotFound()
            ->assertJsonPath('error.codigo', 'RUTA_NO_ENCONTRADA');
    }

    public function test_error_interno_no_expone_detalles(): void
    {
        config(['app.debug' => false]);
        Route::get('/api/v1/prueba-error', fn () => throw new \RuntimeException('secreto interno'));

        $respuesta = $this->getJson('/api/v1/prueba-error')
            ->assertStatus(500)
            ->assertJsonPath('error.codigo', 'ERROR_INTERNO');

        $this->assertArrayNotHasKey('detalles', $respuesta->json('error'));
        $this->assertStringNotContainsString('secreto', $respuesta->getContent());
    }

    public function test_error_app_no_se_reporta_al_log(): void
    {
        Exceptions::fake();
        Route::get('/api/v1/prueba-app', fn () => throw ErrorApp::noEncontrado('No está.'));

        $this->getJson('/api/v1/prueba-app')->assertNotFound()->assertJsonPath('error.codigo', 'NO_ENCONTRADO');

        Exceptions::assertNotReported(ErrorApp::class);
    }

    public function test_abort_403_se_traduce_a_prohibido(): void
    {
        Route::get('/api/v1/prueba-403', fn () => abort(403));

        $this->getJson('/api/v1/prueba-403')
            ->assertForbidden()
            ->assertExactJson(['error' => ['codigo' => 'PROHIBIDO', 'mensaje' => 'No tienes permiso para esta acción.']]);
    }

    public function test_otro_error_http_conserva_su_estado(): void
    {
        Route::get('/api/v1/prueba-410', fn () => abort(410));

        $this->getJson('/api/v1/prueba-410')
            ->assertStatus(410)
            ->assertJsonPath('error.codigo', 'ERROR_HTTP');
    }
}
