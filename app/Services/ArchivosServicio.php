<?php

namespace App\Services;

use App\Exceptions\ErrorApp;
use App\Models\Archivo;
use App\Models\Usuario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Almacenamiento propio de archivos (imágenes y comprobantes) en PostgreSQL.
 *
 * Públicos (fotos de productos): cualquiera puede descargarlos.
 * Privados (comprobantes): solo el propietario o un administrador.
 */
class ArchivosServicio
{
    public const TAMANO_MAXIMO = 5 * 1024 * 1024;

    public const TIPOS_PERMITIDOS = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public const TIPOS_IMAGEN = ['image/jpeg', 'image/png', 'image/webp'];

    /** Comprueba la firma (primeros bytes) del contenido para no confiar solo en el cliente. */
    private function firmaValida(string $mime, string $bytes): bool
    {
        return match ($mime) {
            'image/jpeg' => str_starts_with($bytes, "\xff\xd8\xff"),
            'image/png' => str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
            'image/webp' => substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP',
            'application/pdf' => str_starts_with($bytes, '%PDF-'),
            default => false,
        };
    }

    /** Falla con 413/400 si la subida llegó incompleta o pesa más del máximo. Sin archivo no hace nada. */
    public function verificarSubida(?UploadedFile $archivo): void
    {
        if ($archivo === null) {
            return;
        }
        if (! $archivo->isValid()) {
            $this->rechazarSubidaFallida($archivo->getError());
        }
        if ($archivo->getSize() > self::TAMANO_MAXIMO) {
            throw $this->demasiadoGrande();
        }
    }

    /** Comprueba la subida, el tipo declarado y la firma. Devuelve el contenido y el tipo. @return array{string, string} */
    public function verificar(?UploadedFile $archivo, array $tipos = self::TIPOS_PERMITIDOS): array
    {
        if ($archivo === null) {
            throw ErrorApp::validacion('Falta el archivo (campo "archivo").', null, 'ARCHIVO_REQUERIDO');
        }
        $this->verificarSubida($archivo);

        $bytes = (string) file_get_contents($archivo->getRealPath());
        $mime = $archivo->getClientMimeType();
        if (! in_array($mime, $tipos, true) || ! $this->firmaValida($mime, $bytes)) {
            throw ErrorApp::validacion(
                'Tipo de archivo no permitido. Se aceptan: '.implode(', ', $tipos).'.',
                null,
                'TIPO_ARCHIVO_NO_PERMITIDO',
            );
        }

        return [$bytes, $mime];
    }

    /** Guarda un archivo recibido. Falla con 400/413 si falta, es inválido o no corresponde a los tipos. */
    public function guardar(?UploadedFile $archivo, Usuario $usuario, bool $publico = false, array $tipos = self::TIPOS_PERMITIDOS): Archivo
    {
        [$bytes, $mime] = $this->verificar($archivo, $tipos);

        // PDO no acepta binario como texto: los bytes viajan en base64 y PostgreSQL los decodifica.
        $fila = DB::selectOne(
            "INSERT INTO archivos (mime, tamano, nombre_original, datos, propietario_id, publico)
             VALUES (?, ?, ?, decode(?, 'base64'), ?, ?) RETURNING id",
            [$mime, strlen($bytes), $this->nombreOriginal($archivo), base64_encode($bytes), $usuario->id, $publico],
        );

        return Archivo::findOrFail($fila->id);
    }

    /** Devuelve los metadatos si el usuario puede ver el archivo; si no, 404 (no se revela que existe). */
    public function verificarAcceso(int $id, ?Usuario $usuario): Archivo
    {
        $archivo = Archivo::find($id);
        $puede = $archivo && ($archivo->publico
            || ($usuario && ($usuario->rol === 'admin' || $usuario->id === $archivo->propietario_id)));
        if (! $puede) {
            throw ErrorApp::noEncontrado('El archivo no existe.');
        }

        return $archivo;
    }

    /** @return array{archivo: Archivo, datos: string} */
    public function descargar(int $id, ?Usuario $usuario): array
    {
        $archivo = $this->verificarAcceso($id, $usuario);
        // Consulta explícita: el modelo nunca carga `datos`. PDO devuelve la columna como stream.
        $datos = DB::table('archivos')->where('id', $id)->value('datos');
        if ($datos === null) {
            throw ErrorApp::noEncontrado('El archivo no existe.');
        }

        return ['archivo' => $archivo, 'datos' => is_resource($datos) ? stream_get_contents($datos) : $datos];
    }

    /** Nombre del cliente en UTF-8 válido, sin nulos y de hasta 200 caracteres. */
    private function nombreOriginal(UploadedFile $archivo): string
    {
        $nombre = str_replace("\0", '', mb_scrub($archivo->getClientOriginalName(), 'UTF-8'));

        return mb_substr($nombre, 0, 200, 'UTF-8');
    }

    private function rechazarSubidaFallida(int $codigo): never
    {
        if (in_array($codigo, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw $this->demasiadoGrande();
        }
        throw ErrorApp::validacion('El archivo enviado no es válido.', ['motivo' => $codigo], 'ARCHIVO_INVALIDO');
    }

    private function demasiadoGrande(): ErrorApp
    {
        return new ErrorApp(413, 'ARCHIVO_DEMASIADO_GRANDE', 'El archivo supera el máximo de 5 MB.');
    }
}
