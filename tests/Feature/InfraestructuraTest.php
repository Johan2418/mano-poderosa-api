<?php

namespace Tests\Feature;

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

    public function test_cuerpo_demasiado_grande(): void
    {
        $cuerpo = json_encode(['relleno' => str_repeat('a', 101 * 1024)]);

        $this->call('POST', '/api/v1/nada', [], [], [], ['CONTENT_TYPE' => 'application/json'], $cuerpo)
            ->assertStatus(413)
            ->assertJsonPath('error.codigo', 'CUERPO_DEMASIADO_GRANDE');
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
}
