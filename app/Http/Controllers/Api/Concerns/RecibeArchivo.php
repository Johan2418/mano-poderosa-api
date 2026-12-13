<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Exceptions\ErrorApp;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

trait RecibeArchivo
{
    /** Un solo archivo en el campo "archivo" (como multer.single); si no hay ninguno, null. */
    private function archivoRecibido(Request $peticion): ?UploadedFile
    {
        $recibidos = $peticion->allFiles();
        foreach ($recibidos as $campo => $valor) {
            if ($campo !== 'archivo' || is_array($valor)) {
                throw ErrorApp::validacion('El archivo enviado no es válido.', ['motivo' => 'LIMIT_UNEXPECTED_FILE'], 'ARCHIVO_INVALIDO');
            }
        }

        return $recibidos['archivo'] ?? null;
    }
}
