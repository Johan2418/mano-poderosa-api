<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** La colección de Postman debe cubrir todas las rutas de la API, comprobar cada respuesta y no llevar secretos. */
class PostmanTest extends TestCase
{
    private const CARPETA = 'docs/postman/';

    private function coleccion(): array
    {
        return json_decode(
            file_get_contents(base_path(self::CARPETA.'ManoDura.postman_collection.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    /** @return list<array> Peticiones de todas las carpetas. */
    private function peticiones(): array
    {
        return array_merge(...array_column($this->coleccion()['item'], 'item'));
    }

    public function test_la_coleccion_coincide_con_las_rutas(): void
    {
        $documentadas = [];
        foreach ($this->peticiones() as $item) {
            // Las variables de la ruta ({{productoId}}...) equivalen a {id}.
            $ruta = preg_replace('/\{\{\w+\}\}/', '{id}', implode('/', $item['request']['url']['path']));
            $documentadas[] = "{$item['request']['method']} {$ruta}";
        }
        // El recorrido repite algunas rutas para mostrar sus errores.
        $documentadas = array_values(array_unique($documentadas));

        $registradas = [];
        foreach (Route::getRoutes() as $ruta) {
            if ($ruta->uri() === 'salud' || str_starts_with($ruta->uri(), 'api/v1/')) {
                $registradas[] = "{$ruta->methods()[0]} {$ruta->uri()}";
            }
        }

        sort($documentadas);
        sort($registradas);
        $this->assertCount(40, $documentadas);
        $this->assertSame($registradas, $documentadas);
    }

    public function test_cada_peticion_comprueba_su_respuesta_y_sus_archivos_existen(): void
    {
        foreach ($this->peticiones() as $item) {
            $pruebas = array_filter($item['event'], fn ($evento) => $evento['listen'] === 'test');
            $this->assertStringContainsString('pm.response.to.have.status', json_encode($pruebas), $item['name']);

            foreach ($item['request']['body']['formdata'] ?? [] as $campo) {
                if ($campo['type'] === 'file') {
                    $this->assertFileExists(base_path(self::CARPETA.$campo['src']), $item['name']);
                }
            }
        }
    }

    public function test_el_cambio_de_clave_muestra_el_push_token_del_dispositivo(): void
    {
        $cambio = collect($this->peticiones())->firstWhere('name', 'Cambiar clave del cliente');

        $cuerpo = json_decode(str_replace(['{{clienteClave}}', '{{claveNueva}}'], 'x', $cambio['request']['body']['raw']), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['claveActual', 'claveNueva', 'pushToken'], array_keys($cuerpo));
        $this->assertMatchesRegularExpression('/^ExponentPushToken\[.+\]$/', $cuerpo['pushToken']);
    }

    public function test_las_credenciales_se_versionan_vacias(): void
    {
        $variables = array_column($this->coleccion()['variable'], 'value', 'key');
        foreach (['adminCorreo', 'adminClave', 'clienteCorreo', 'clienteClave', 'tokenAdmin', 'tokenCliente'] as $secreta) {
            $this->assertSame('', $variables[$secreta], $secreta);
        }
    }
}
