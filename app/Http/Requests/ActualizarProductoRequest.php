<?php

namespace App\Http\Requests;

use Illuminate\Validation\Validator;

class ActualizarProductoRequest extends ProductoRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            // Solo booleanos JSON: ni "true" ni 0/1.
            'activo' => ['sometimes', 'bail', 'required', fn ($campo, $valor, $fallar) => is_bool($valor)
                ? null : $fallar('El campo activo debe ser verdadero o falso.')],
        ];
    }

    /** Como `.strict()` de zod: una clave desconocida (p. ej. `stock`) es un error. */
    public function after(): array
    {
        return [function (Validator $validador) {
            foreach (array_diff(array_keys($this->getInputSource()->all()), array_keys($this->rules())) as $clave) {
                $validador->errors()->add(
                    (string) $clave,
                    $clave === 'stock'
                        ? 'El stock solo se cambia con reposición o conteo.'
                        : 'Campo no permitido.',
                );
            }
        }];
    }

    /** Solo los campos enviados: lo omitido no cambia y `null` borra los opcionales. */
    public function datos(): array
    {
        $datos = $this->columnas();
        if (array_key_exists('activo', $this->validated())) {
            $datos['activo'] = $this->validated('activo');
        }

        return $datos;
    }
}
