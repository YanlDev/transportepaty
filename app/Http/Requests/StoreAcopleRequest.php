<?php

namespace App\Http\Requests;

use App\Enums\TipoVehiculo;
use App\Models\Acople;
use App\Models\Vehiculo;
use App\Services\AcoplesDeUnidades;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Con qué carreta y con qué conductor queda un tracto, y desde qué día.
 * Los dos pueden ir vacíos (el tracto queda suelto), pero algo tiene que
 * cambiar respecto de lo que ya regía.
 */
class StoreAcopleRequest extends FormRequest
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
            'carreta_id' => ['nullable', 'integer', Rule::exists('vehiculos', 'id')->where('tipo', TipoVehiculo::Carreta->value)->whereNull('deleted_at')],
            'conductor_id' => ['nullable', 'integer', Rule::exists('conductores', 'id')->where('activo', true)],
            'desde' => ['required', 'date', 'before_or_equal:today'],
            'nota' => ['nullable', 'string', 'max:300'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'carreta_id.exists' => 'Esa carreta no está en el padrón.',
            'conductor_id.exists' => 'Ese conductor no está activo.',
            'desde.required' => 'Anota desde qué día.',
            'desde.before_or_equal' => 'La fecha no puede ser futura.',
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $tracto = $this->route('vehiculo');

                if (! $tracto instanceof Vehiculo || $validator->errors()->isNotEmpty()) {
                    return;
                }

                $carretaId = $this->filled('carreta_id') ? $this->integer('carreta_id') : null;
                $conductorId = $this->filled('conductor_id') ? $this->integer('conductor_id') : null;
                $afectados = app(AcoplesDeUnidades::class)->afectados($tracto, $carretaId, $conductorId);
                $vigente = $afectados->firstWhere('tracto_id', $tracto->id);

                if ($vigente?->carreta_id === $carretaId && $vigente?->conductor_id === $conductorId) {
                    $validator->errors()->add('carreta_id', $vigente === null
                        ? 'Elige la carreta o el conductor.'
                        : 'Es lo mismo que ya tiene: cambia la carreta o el conductor.');

                    return;
                }

                // Un cambio no puede empezar antes que lo que viene a cerrar.
                $posterior = $afectados
                    ->filter(fn (Acople $acople): bool => $acople->desde->toDateString() > $this->date('desde')?->toDateString())
                    ->sortByDesc('desde')
                    ->first();

                if ($posterior !== null) {
                    $validator->errors()->add('desde', "No puede ser antes del {$posterior->desde->format('d/m/Y')}: desde ese día rige el acople de {$posterior->tracto->placa}.");
                }
            },
        ];
    }
}
