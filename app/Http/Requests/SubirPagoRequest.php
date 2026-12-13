<?php

namespace App\Http\Requests;

use App\Http\Controllers\Api\Concerns\RecibeArchivo;
use App\Services\ArchivosServicio;
use App\Support\Dinero;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Comprobante (multipart). Orden de errores como en Node: forma y tamaño del multipart, luego el cuerpo.
 * La presencia y el contenido del archivo los comprueba el servicio después.
 */
class SubirPagoRequest extends FormRequest
{
    use RecibeArchivo;

    protected function prepareForValidation(): void
    {
        $this->container->make(ArchivosServicio::class)->verificarSubida($this->archivoRecibido($this));
    }

    public function rules(): array
    {
        return [
            'monto' => ['bail', 'required', 'numeric', function ($campo, $valor, $fallar) {
                if ((float) $valor > Dinero::MAXIMO) {
                    $fallar('El monto no puede superar '.Dinero::MAXIMO.'.');
                } elseif ($this->centavos($valor) <= 0) {
                    $fallar('Debe ser mayor que 0.');
                }
            }],
            'nota' => ['bail', 'nullable', 'string', 'max:300'],
        ];
    }

    public function messages(): array
    {
        return [
            'monto.required' => 'El monto es obligatorio.',
            'monto.numeric' => 'El monto debe ser un número.',
            'nota.string' => 'La nota debe ser un texto.',
            'nota.max' => 'La nota no puede superar 300 caracteres.',
        ];
    }

    public function archivo(): ?UploadedFile
    {
        return $this->archivoRecibido($this);
    }

    /** Monto en centavos enteros (redondeo de Node: `Math.round(n * 100)`). */
    public function monto(): int
    {
        return $this->centavos($this->validated('monto'));
    }

    public function nota(): ?string
    {
        return $this->validated('nota');
    }

    private function centavos(mixed $valor): int
    {
        return Dinero::centavos(Dinero::redondear((float) $valor));
    }
}
