<?php

namespace App\Http\Requests;

use App\Models\GastoOrden;
use App\Services\Archivos\ReglasDeArchivo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Un gasto manual de la orden: lo que se pagó sin pedido de servicio, con la
 * foto o el PDF de su comprobante. La fecha llega en hora de Lima.
 */
class StoreGastoOrdenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'descripcion' => ['required', 'string', 'min:3', 'max:300'],
            'proveedor' => ['nullable', 'string', 'max:200'],
            'numero_comprobante' => ['nullable', 'string', 'max:60'],
            'monto' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'fecha' => ['required', 'date'],
            'comprobantes' => ['nullable', 'array', 'max:'.GastoOrden::MAXIMO_COMPROBANTES],
            'comprobantes.*' => ReglasDeArchivo::imagenOPdf(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'descripcion.required' => 'Escribe qué se pagó.',
            'monto.required' => 'Pon el monto pagado.',
            'comprobantes.max' => 'Hasta '.GastoOrden::MAXIMO_COMPROBANTES.' archivos por gasto.',
        ];
    }
}
