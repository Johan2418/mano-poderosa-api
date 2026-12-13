<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** La colección de Postman debe cubrir exactamente las rutas de la API. */
class PostmanTest extends TestCase
{
    public function test_la_coleccion_coincide_con_las_rutas(): void
    {
        $coleccion = json_decode(
            file_get_contents(base_path('docs/postman/ManoDura.postman_collection.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $documentadas = [];
        foreach ($coleccion['item'] as $carpeta) {
            foreach ($carpeta['item'] as $item) {
                // Las variables de la ruta ({{productoId}}...) equivalen a {id}.
                $ruta = preg_replace('/\{\{\w+\}\}/', '{id}', implode('/', $item['request']['url']['path']));
                $documentadas[] = "{$item['request']['method']} {$ruta}";
            }
        }

        $registradas = [];
        foreach (Route::getRoutes() as $ruta) {
            if ($ruta->uri() === 'salud' || str_starts_with($ruta->uri(), 'api/v1/')) {
                $registradas[] = "{$ruta->methods()[0]} {$ruta->uri()}";
            }
        }

        sort($documentadas);
        sort($registradas);
        $this->assertCount(36, $documentadas);
        $this->assertSame($registradas, $documentadas);
    }
}
