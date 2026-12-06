<?php

namespace App\Http\Requests;

use App\Enums\AreaGasto;
use App\Services\Archivos\ReglasDeArchivo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Pedir un vale de gasto: qué se paga, cuánto, a quién y para qué. El área
 * sale del rol de quien pide; solo viaja si la corrige.
 */
class ValeGastoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'ruc' => $this->filled('ruc') ? preg_replace('/\D/', '', (string) $this->input('ruc')) : null,
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'area' => ['nullable', Rule::enum(AreaGasto::class)],
            'categoria_gasto_id' => ['required', 'integer', Rule::exists('categorias_gasto', 'id')->where('activa', true)],
            'concepto' => ['required', 'string', 'min:3', 'max:255'],
            'motivo' => ['required', 'string', 'min:5', 'max:1000'],
            'monto' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'beneficiario' => ['required', 'string', 'min:3', 'max:255'],
            // El RUC de quien factura, si lo tiene: con él el gasto queda en
            // el historial del proveedor.
            'ruc' => ['nullable', 'digits:11'],
            // Para qué es: las unidades (tractos y carretas) y los conductores
            // que hagan falta, o nada si es un gasto general del área.
            'vehiculos' => ['nullable', 'array', 'max:30'],
            'vehiculos.*' => ['integer', 'distinct', Rule::exists('vehiculos', 'id')],
            'conductores' => ['nullable', 'array', 'max:30'],
            'conductores.*' => ['integer', 'distinct', Rule::exists('conductores', 'id')],
            // El envío a recargar que este vale paga, si se pide desde ahí.
            'recarga_equipamiento_id' => ['nullable', 'integer', Rule::exists('recargas_equipamiento', 'id')],
            'sustento' => ['nullable', 'array', 'max:3'],
            'sustento.*' => ReglasDeArchivo::imagenOPdf(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'categoria_gasto_id.required' => 'Elige en qué categoría cae el gasto.',
            'concepto.required' => 'Di qué se va a pagar.',
            'motivo.required' => 'Di para qué es el gasto.',
            'motivo.min' => 'Explica un poco más para qué es el gasto.',
            'monto.required' => 'Pon cuánto se va a gastar.',
            'monto.gt' => 'El monto tiene que ser mayor a cero.',
            'beneficiario.required' => 'Di a quién se le va a pagar.',
            'ruc.digits' => 'El RUC tiene 11 dígitos.',
            'sustento.max' => 'Hasta :max archivos de sustento por vale.',
            'sustento.*.mimetypes' => 'El sustento tiene que ser un PDF o una foto (JPG, PNG, WEBP o HEIC).',
        ];
    }
}
