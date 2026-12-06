<?php

namespace App\Http\Requests\Almacen;

use App\Services\RelojOperativo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Mandar a recargar los extintores que el almacén tiene esperando: cuáles,
 * a qué proveedor y cuándo se llevaron.
 */
class EnviarRecargaRequest extends FormRequest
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
            'piezas' => ['required', 'array', 'min:1', 'max:100'],
            'piezas.*' => ['integer', 'distinct'],
            'proveedor' => ['required', 'string', 'min:3', 'max:150'],
            'fecha' => ['required', 'date', 'before_or_equal:'.RelojOperativo::hoy()],
            'observacion' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'piezas.required' => 'Marca cuáles se van a recargar.',
            'proveedor.required' => 'Di a qué proveedor se llevan.',
            'fecha.before_or_equal' => 'La fecha no puede ser futura.',
        ];
    }
}
