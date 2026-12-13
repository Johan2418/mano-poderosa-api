<?php

namespace App\Http\Requests;

use App\Services\StockServicio;
use App\Support\Dinero;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Cuerpo de la entrega: código de retiro, forma de pago y datos opcionales del pago. */
class EntregarRequest extends FormRequest
{
    public const FORMAS_PAGO = ['efectivo', 'transferencia', 'credito', 'parcial'];

    public function rules(): array
    {
        return [
            // Texto de 4 dígitos ASCII: \z no admite el salto de línea final que deja pasar `$`.
            'codigo' => ['bail', 'required', 'string', 'regex:/\A[0-9]{4}\z/'],
            'formaPago' => ['bail', 'required', 'string', Rule::in(self::FORMAS_PAGO)],
            // Con cualquier forma de pago, si se envía debe ser > 0 (igual que Node); el rango parcial lo valida el servicio.
            'montoPagado' => ['sometimes', 'bail', 'required', 'numeric', function ($campo, $valor, $fallar) {
                if ((float) $valor > Dinero::MAXIMO) {
                    $fallar('El monto no puede superar '.Dinero::MAXIMO.'.');
                } elseif (Dinero::redondear((float) $valor) <= 0) {
                    $fallar('Debe ser mayor que 0.');
                }
            }],
            'comprobanteArchivoId' => ['bail', 'nullable', 'integer', 'min:1', 'max:'.StockServicio::MAXIMO],
        ];
    }

    public function messages(): array
    {
        return [
            'codigo.*' => 'El código tiene 4 dígitos.',
            'formaPago.*' => 'La forma de pago debe ser '.implode(', ', self::FORMAS_PAGO).'.',
            'montoPagado.required' => 'El monto pagado debe ser un número mayor que 0.',
            'montoPagado.numeric' => 'El monto pagado debe ser un número mayor que 0.',
            'comprobanteArchivoId.*' => 'El comprobante no es válido.',
        ];
    }

    /** @return array{codigo: string, formaPago: string, montoPagado: ?float, comprobanteArchivoId: ?int} */
    public function datos(): array
    {
        $v = $this->validated();

        return [
            'codigo' => $v['codigo'],
            'formaPago' => $v['formaPago'],
            'montoPagado' => isset($v['montoPagado']) ? Dinero::redondear((float) $v['montoPagado']) : null,
            'comprobanteArchivoId' => isset($v['comprobanteArchivoId']) ? (int) $v['comprobanteArchivoId'] : null,
        ];
    }
}
