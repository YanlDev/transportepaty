<?php

namespace App\Http\Requests;

use App\Services\RelojOperativo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Anotar la recarga de un extintor que no dejó su unidad: dónde se recargó,
 * cuándo y hasta cuándo vale ahora.
 */
class RecargarPiezaRequest extends FormRequest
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
            'proveedor' => ['required', 'string', 'min:3', 'max:150'],
            'fecha' => ['required', 'date', 'before_or_equal:'.RelojOperativo::hoy()],
            'vence_el' => ['required', 'date', 'after:fecha'],
            'costo' => ['nullable', 'numeric', 'min:0', 'max:999999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'proveedor.required' => 'Di dónde se recargó.',
            'fecha.before_or_equal' => 'La fecha no puede ser futura.',
            'vence_el.required' => 'Pon hasta cuándo vale la recarga.',
            'vence_el.after' => 'El vencimiento nuevo tiene que ser posterior a la recarga.',
        ];
    }
}
