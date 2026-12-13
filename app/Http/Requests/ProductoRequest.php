<?php

namespace App\Http\Requests;

use App\Support\Dinero;
use Illuminate\Foundation\Http\FormRequest;

/** Campos que comparten crear y actualizar un producto (PATCH: solo se validan los enviados). */
abstract class ProductoRequest extends FormRequest
{
    protected const PRECIO_MAXIMO = 9999999999;

    /** @var array<string, string> Nombre en el JSON => columna. */
    private const COLUMNAS = [
        'nombre' => 'nombre',
        'precio' => 'precio',
        'codigoBarras' => 'codigo_barras',
        'imagenUrl' => 'imagen_url',
        'latitud' => 'latitud',
        'longitud' => 'longitud',
        'precision' => 'precision',
    ];

    public function rules(): array
    {
        $enviado = $this->isMethod('PATCH') ? ['sometimes'] : [];

        return [
            'nombre' => [...$enviado, 'bail', 'required', 'string', 'max:120'],
            'precio' => [...$enviado, 'bail', 'required', 'numeric', $this->precioValido(...)],
            // Solo texto: un número JSON ya habría perdido los ceros a la izquierda.
            'codigoBarras' => [...$enviado, 'bail', 'nullable', 'string', 'regex:/^[0-9]{8,14}\z/'],
            'imagenUrl' => [...$enviado, 'bail', 'nullable', 'string', 'max:500'],
            'latitud' => [...$enviado, 'bail', 'nullable', 'numeric', $this->finito(...)],
            'longitud' => [...$enviado, 'bail', 'nullable', 'numeric', $this->finito(...)],
            'precision' => [...$enviado, 'bail', 'nullable', 'numeric', $this->finito(...)],
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre es obligatorio.',
            'nombre.string' => 'El nombre es obligatorio.',
            'nombre.max' => 'El nombre no puede superar 120 caracteres.',
            'precio.required' => 'El precio es obligatorio.',
            'precio.numeric' => 'El precio debe ser un número.',
            'codigoBarras.string' => 'El código de barras debe tener entre 8 y 14 dígitos.',
            'codigoBarras.regex' => 'El código de barras debe tener entre 8 y 14 dígitos.',
            'imagenUrl.string' => 'La imagen debe ser un texto.',
            'imagenUrl.max' => 'La imagen no puede superar 500 caracteres.',
            'latitud.numeric' => 'La latitud debe ser un número.',
            'longitud.numeric' => 'La longitud debe ser un número.',
            'precision.numeric' => 'La precisión debe ser un número.',
        ];
    }

    /** Redondea a 2 decimales como `Math.round(n * 100) / 100` de Node. */
    public static function redondear(float $valor): float
    {
        return Dinero::redondear($valor);
    }

    /** Mayor que 0 después de redondear y dentro de NUMERIC(12,2). */
    private function precioValido(string $campo, mixed $valor, \Closure $fallar): void
    {
        $numero = (float) $valor;
        if ($numero > self::PRECIO_MAXIMO) {
            $fallar('El precio no puede superar '.self::PRECIO_MAXIMO.'.');
        } elseif (self::redondear($numero) <= 0) {
            $fallar('Debe ser mayor que 0.');
        }
    }

    private function finito(string $campo, mixed $valor, \Closure $fallar): void
    {
        if (! is_finite((float) $valor)) {
            $fallar('El valor debe ser un número finito.');
        }
    }

    /** Datos validados con los nombres de columna y los números ya convertidos. */
    protected function columnas(): array
    {
        $validados = $this->validated();
        $datos = [];
        foreach (self::COLUMNAS as $campo => $columna) {
            if (! array_key_exists($campo, $validados)) {
                continue;
            }
            $valor = $validados[$campo];
            $datos[$columna] = match ($campo) {
                'precio' => self::redondear((float) $valor),
                'latitud', 'longitud', 'precision' => $valor === null ? null : (float) $valor,
                default => $valor,
            };
        }

        return $datos;
    }
}
