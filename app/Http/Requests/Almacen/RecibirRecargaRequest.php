<?php

namespace App\Http\Requests\Almacen;

use App\Models\RecargaEquipamiento;
use App\Services\RelojOperativo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Recibir los extintores que volvieron de recargarse: cada uno con su
 * vencimiento nuevo, y lo que costó el envío.
 */
class RecibirRecargaRequest extends FormRequest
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
            'fecha' => ['required', 'date', 'before_or_equal:'.RelojOperativo::hoy()],
            'costo' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            // El vencimiento nuevo de cada pieza, por su id.
            'vencimientos' => ['required', 'array'],
            'vencimientos.*' => ['required', 'date', 'after:fecha'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $recarga = $this->route('recarga');

                if (! $recarga instanceof RecargaEquipamiento || $validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($recarga->estaRecibida()) {
                    $validator->errors()->add('fecha', "El envío {$recarga->numero()} ya se recibió.");

                    return;
                }

                if ($this->date('fecha')?->lt($recarga->enviado_el)) {
                    $validator->errors()->add('fecha', 'No pueden volver antes de haberse enviado.');
                }

                foreach ($recarga->piezas()->pluck('pieza_equipamiento_id') as $piezaId) {
                    if (! $this->filled("vencimientos.{$piezaId}")) {
                        $validator->errors()->add("vencimientos.{$piezaId}", 'Pon hasta cuándo vale la recarga.');
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fecha.before_or_equal' => 'La fecha no puede ser futura.',
            'vencimientos.required' => 'Pon el vencimiento nuevo de cada uno.',
            'vencimientos.*.required' => 'Pon hasta cuándo vale la recarga.',
            'vencimientos.*.after' => 'El vencimiento nuevo tiene que ser posterior a la recepción.',
        ];
    }
}
