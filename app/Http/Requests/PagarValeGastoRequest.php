<?php

namespace App\Http\Requests;

use App\Enums\MedioPago;
use App\Services\Archivos\ReglasDeArchivo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Anotar el pago de un vale de gasto aprobado: cuándo se pagó y por qué
 * medio. Lo que pasa por el banco lleva su número de operación y su voucher;
 * el efectivo, no.
 */
class PagarValeGastoRequest extends FormRequest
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
        $porBanco = Rule::requiredIf(fn (): bool => MedioPago::tryFrom((string) $this->input('medio'))?->dejaVoucher() ?? false);

        return [
            'fecha' => ['required', 'date', 'before_or_equal:today'],
            'medio' => ['required', Rule::enum(MedioPago::class)],
            'numero_operacion' => [$porBanco, 'nullable', 'string', 'max:60'],
            'voucher' => [$porBanco, 'nullable', ...ReglasDeArchivo::imagenOPdf()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fecha.required' => 'Pon el día en que se pagó.',
            'fecha.before_or_equal' => 'El pago no puede tener fecha de mañana.',
            'medio.required' => 'Di cómo se pagó.',
            'numero_operacion.required' => 'Pon el número de operación.',
            'voucher.required' => 'Sube el voucher del pago.',
        ];
    }
}
