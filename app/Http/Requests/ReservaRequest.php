<?php

namespace App\Http\Requests;

use App\Services\StockServicio;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/** Cuerpo de crear y editar una reserva. */
class ReservaRequest extends FormRequest
{
    private const MAXIMO_ITEMS = 50;

    /** Fecha real, con segundos y zona obligatoria: lo mismo que acepta `z.iso.datetime({ offset: true })`. */
    private const FECHA_HORA = '/^(\d{4})-(\d\d)-(\d\d)T((?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)(\.\d+)?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/';

    public function rules(): array
    {
        $items = $this->input('items');
        // Con una lista demasiado larga basta el error de `items`: no se revisa cada elemento.
        $porItem = is_array($items) && count($items) <= self::MAXIMO_ITEMS ? [
            'items.*' => ['bail', 'array'],
            'items.*.productoId' => ['bail', 'required', 'integer', 'min:1', 'max:'.StockServicio::MAXIMO],
            'items.*.cantidad' => ['bail', 'required', 'integer', 'min:1', 'max:1000'],
        ] : [];

        return [
            'items' => ['bail', 'required', 'array', 'list', 'max:'.self::MAXIMO_ITEMS],
            ...$porItem,
            'nota' => [
                'bail', 'nullable', 'string', 'max:500',
                // Un texto que no es UTF-8 válido haría fallar la inserción en PostgreSQL.
                fn ($campo, $valor, $fallar) => mb_check_encoding($valor, 'UTF-8') ? null : $fallar('La nota no es un texto válido.'),
            ],
            'horaRetiro' => ['bail', 'nullable', 'string', function ($campo, $valor, $fallar) {
                $hora = self::leerHora($valor);
                if (! $hora) {
                    $fallar('La hora de retiro debe ser una fecha ISO 8601 con zona horaria.');
                } elseif ($hora->addHours(config('manodura.reserva_horas_vencimiento'))->year > 9999) {
                    $fallar('La hora de retiro es demasiado lejana.');
                }
            }],
            // Solo al crear: editar ya es repetible sin efectos.
            ...($this->isMethod('POST') ? ['claveIdempotencia' => ['bail', 'nullable', 'string', 'uuid']] : []),
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'La reserva debe tener al menos un producto.',
            'items.array' => 'Los productos deben ser una lista.',
            'items.list' => 'Los productos deben ser una lista.',
            'items.max' => 'La reserva no puede tener más de '.self::MAXIMO_ITEMS.' productos.',
            'items.*.array' => 'El producto no es válido.',
            'items.*.productoId.*' => 'El producto no es válido.',
            'items.*.cantidad.required' => 'La cantidad es obligatoria.',
            'items.*.cantidad.integer' => 'La cantidad debe ser un número entero.',
            'items.*.cantidad.min' => 'La cantidad debe ser mayor que 0.',
            'items.*.cantidad.max' => 'La cantidad no puede superar 1000.',
            'nota.string' => 'La nota debe ser un texto.',
            'nota.max' => 'La nota no puede superar 500 caracteres.',
            'horaRetiro.string' => 'La hora de retiro debe ser una fecha ISO 8601 con zona horaria.',
            'claveIdempotencia.string' => 'La clave de idempotencia debe ser un UUID.',
            'claveIdempotencia.uuid' => 'La clave de idempotencia debe ser un UUID.',
        ];
    }

    /** @return list<array{productoId: int, cantidad: int}> */
    public function items(): array
    {
        return array_map(
            fn ($item) => ['productoId' => (int) $item['productoId'], 'cantidad' => (int) $item['cantidad']],
            $this->validated('items'),
        );
    }

    /**
     * Solo los campos enviados: al editar, lo omitido se conserva y `null` lo borra.
     *
     * @return array{nota?: ?string, horaRetiro?: ?CarbonImmutable}
     */
    public function opcionales(): array
    {
        $datos = array_intersect_key($this->validated(), ['nota' => true, 'horaRetiro' => true]);
        if (isset($datos['horaRetiro'])) {
            $datos['horaRetiro'] = self::leerHora($datos['horaRetiro']);
        }

        return $datos;
    }

    public function claveIdempotencia(): ?string
    {
        return $this->validated('claveIdempotencia');
    }

    /** Instante en UTC con milisegundos (el resto de la fracción se descarta); null si no es válido. */
    private static function leerHora(string $valor): ?CarbonImmutable
    {
        if (! preg_match(self::FECHA_HORA, $valor, $p)) {
            return null;
        }
        [, $anio, $mes, $dia, $hora, $fraccion, $zona] = $p;
        // checkdate() no admite el año 0; el 2000 tiene su mismo calendario (bisiesto).
        if (! checkdate((int) $mes, (int) $dia, (int) $anio ?: 2000)) {
            return null;
        }

        return CarbonImmutable::parse("{$anio}-{$mes}-{$dia}T{$hora}".substr($fraccion, 0, 4).$zona)->utc();
    }
}
