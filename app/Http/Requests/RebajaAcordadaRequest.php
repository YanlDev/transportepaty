<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * La rebaja que el proveedor acepta después de aprobado: el monto nuevo y
 * por qué. Que sea menor al de hoy lo revisa quien la aplica.
 */
class RebajaAcordadaRequest extends FormRequest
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
            'monto' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'monto.required' => 'Pon el monto acordado.',
            'monto.gt' => 'El monto tiene que ser mayor a cero.',
            'motivo.required' => 'Di cómo se acordó la rebaja.',
            'motivo.min' => 'Explica un poco más cómo se acordó la rebaja.',
        ];
    }
}
