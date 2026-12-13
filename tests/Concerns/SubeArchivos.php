<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/** Ayudas para pruebas con archivos subidos; borra los temporales al terminar cada prueba. */
trait SubeArchivos
{
    /** Firma de un PNG válido. */
    private const PNG = "\x89PNG\r\n\x1a\n";

    /** @var list<string> */
    private array $temporales = [];

    protected function tearDown(): void
    {
        foreach ($this->temporales as $ruta) {
            if (is_file($ruta)) {
                unlink($ruta);
            }
        }
        $this->temporales = [];

        parent::tearDown();
    }

    /** Archivo subido con el tipo declarado indicado (sin adivinarlo por el contenido). */
    private function subido(string $contenido, string $nombre = 'foto.png', string $mime = 'image/png', int $error = UPLOAD_ERR_OK): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'arc');
        $this->temporales[] = $ruta;
        file_put_contents($ruta, $contenido);

        return new UploadedFile($ruta, $nombre, $mime, $error, true);
    }

    /** POST multipart con la cabecera de token (call() no usa withToken por sí solo). */
    private function enviarMultipart(string $url, array $archivos, array $campos = []): TestResponse
    {
        $servidor = array_merge($this->serverVariables, $this->transformHeadersToServerVars($this->defaultHeaders), ['HTTP_ACCEPT' => 'application/json']);

        return $this->call('POST', $url, $campos, [], $archivos, $servidor);
    }
}
