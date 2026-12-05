<?php

namespace App\Http\Requests;

use App\Models\DetalleConteoEquipamiento;
use App\Models\ItemEquipamiento;
use App\Models\Vehiculo;
use App\Services\Archivos\ReglasDeArchivo;
use App\Services\EquipamientoDeUnidades;
use App\Services\LevantamientoDeUnidad;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * El levantamiento del equipamiento de una unidad en base: cuánto hay de
 * cada cosa, con su nota, sus fotos y, si lo tiene, su vencimiento.
 *
 * El primer conteo de un ítem es su saldo inicial: lo que la unidad ya
 * tenía. Desde ahí el conteo comprueba, no agrega: no puede haber más de lo
 * asignado, porque lo nuevo sale del almacén con vale o llega de otra unidad.
 */
class StoreConteoEquipamientoRequest extends FormRequest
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
            'fecha' => ['required', 'date', 'before_or_equal:today'],
            'observacion' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'distinct', Rule::exists('items_equipamiento', 'id')->where('activo', true)],
            'items.*.buenas' => ['required', 'integer', 'min:0', 'max:999'],
            'items.*.danadas' => ['required', 'integer', 'min:0', 'max:999'],
            // De lo contado, cuántas van en la carreta que la unidad jala.
            'items.*.en_carreta' => ['nullable', 'integer', 'min:0', 'max:999'],
            'items.*.nota' => ['nullable', 'string', 'max:300'],
            'items.*.vence_el' => ['nullable', 'date'],
            'items.*.fotos' => ['nullable', 'array', 'max:'.DetalleConteoEquipamiento::MAXIMO_FOTOS],
            'items.*.fotos.*' => ReglasDeArchivo::imagen(),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $vehiculo = $this->route('vehiculo');

                if (! $vehiculo instanceof Vehiculo || $validator->errors()->isNotEmpty()) {
                    return;
                }

                $estado = app(EquipamientoDeUnidades::class)->paraVehiculo($vehiculo);

                if ($estado['acoplada']) {
                    $validator->errors()->add('items', "{$vehiculo->placa} está acoplada: se levanta junto con su tracto.");

                    return;
                }

                $filas = collect($estado['items'])->keyBy('id');
                $nombres = ItemEquipamiento::query()->pluck('nombre', 'id');
                $levantamiento = app(LevantamientoDeUnidad::class);

                foreach ((array) $this->input('items', []) as $indice => $item) {
                    $fila = $filas->get((int) $item['id']);

                    if ($fila === null) {
                        $validator->errors()->add("items.{$indice}.id", "{$nombres->get((int) $item['id'])} no es equipamiento de esta unidad.");

                        continue;
                    }

                    $contado = (int) $item['buenas'] + (int) $item['danadas'];

                    if ((int) ($item['en_carreta'] ?? 0) > $contado) {
                        $validator->errors()->add("items.{$indice}.en_carreta", "{$fila['nombre']}: en la carreta no puede haber más de las {$contado} que se contaron.");

                        continue;
                    }

                    if ($levantamiento->plan($fila, (int) $item['buenas'], (int) $item['danadas'], (int) ($item['en_carreta'] ?? 0))['sobra']) {
                        $validator->errors()->add(
                            "items.{$indice}.buenas",
                            "{$fila['nombre']}: la unidad tiene asignadas {$fila['asignado']} y se contaron {$contado}. Lo que se agrega sale del almacén con vale o llega de otra unidad con un traslado.",
                        );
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
            'items.*.buenas.required' => 'Anota cuántas hay, aunque sea 0.',
            'items.*.danadas.required' => 'Anota cuántas dañadas hay, aunque sea 0.',
            'fecha.before_or_equal' => 'La fecha no puede ser futura.',
            'items.*.fotos.max' => 'Cada ítem admite hasta '.DetalleConteoEquipamiento::MAXIMO_FOTOS.' fotos.',
            'items.*.fotos.*.max' => 'Cada foto debe pesar menos de 10 MB.',
            'items.*.fotos.*.mimetypes' => 'Cada foto debe ser JPG, PNG, WEBP o HEIC.',
        ];
    }
}
