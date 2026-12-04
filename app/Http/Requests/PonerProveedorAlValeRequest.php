<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Decir a qué proveedor se le paga un vale de gasto que ya existe: el RUC
 * de quien factura, que muchas veces recién se sabe al pagar.
 */
class PonerProveedorAlValeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['ruc' => preg_replace('/\D/', '', (string) $this->input('ruc'))]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ruc' => ['required', 'digits:11'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ruc.required' => 'Escribe el RUC de quien factura.',
            'ruc.digits' => 'El RUC tiene 11 dígitos.',
        ];
    }
}
