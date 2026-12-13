<?php

namespace App\Http\Requests;

class CrearProductoRequest extends ProductoRequest
{
    private const STOCK_MAXIMO = 2147483647;

    public function rules(): array
    {
        return parent::rules() + [
            'stock' => ['bail', 'nullable', 'integer', 'min:0', 'max:'.self::STOCK_MAXIMO],
        ];
    }

    public function messages(): array
    {
        return parent::messages() + [
            'stock.integer' => 'El stock debe ser un número entero.',
            'stock.min' => 'El stock no puede ser negativo.',
            'stock.max' => 'El stock no puede superar '.self::STOCK_MAXIMO.'.',
        ];
    }

    /** Columnas del producto; sin stock el valor inicial es 0. */
    public function datos(): array
    {
        return $this->columnas() + ['stock' => (int) ($this->validated('stock') ?? 0)];
    }
}
