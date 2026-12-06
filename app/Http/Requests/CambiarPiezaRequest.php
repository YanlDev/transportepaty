<?php

namespace App\Http\Requests;

use App\Enums\EstadoPiezaEnAlmacen;
use App\Models\PiezaEquipamiento;
use App\Models\Vehiculo;
use App\Rules\FechaDelAlmacen;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Cambiar el extintor de una unidad por otro: sale el suyo (al almacén, por
 * recargar) y entra uno de los que el almacén tiene listos, o uno nuevo del
 * stock. Pasa por el kardex, así que la fecha es del mes abierto.
 */
class CambiarPiezaRequest extends FormRequest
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
            'pieza_sale_id' => ['required', 'integer'],
            // Vacío: entra uno nuevo del stock, y recibe código.
            'pieza_entra_id' => ['nullable', 'integer', 'different:pieza_sale_id'],
            'fecha' => ['required', 'date', new FechaDelAlmacen],
            'para_recargar' => ['nullable', 'boolean'],
            'vence_el' => ['nullable', 'date'],
            'motivo' => ['nullable', 'string', 'max:500'],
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

                $sale = $this->sale();

                if ($sale === null || $sale->vehiculo_id !== $vehiculo->id) {
                    $validator->errors()->add('pieza_sale_id', "Elige cuál sale de {$vehiculo->placa}, por su código.");

                    return;
                }

                if (! $sale->item->se_recarga) {
                    $validator->errors()->add('pieza_sale_id', "{$sale->item->nombre} no se cambia por uno recargado: devuélvelo al almacén o dalo de baja.");

                    return;
                }

                if ($this->filled('pieza_entra_id') && $this->entra()?->item_equipamiento_id !== $sale->item_equipamiento_id) {
                    $validator->errors()->add('pieza_entra_id', 'Ese ya no está listo en el almacén: elige otro.');
                }
            },
        ];
    }

    /** La que tiene la unidad y va a salir. */
    public function sale(): ?PiezaEquipamiento
    {
        return PiezaEquipamiento::query()->enUso()->with('item')->whereKey($this->integer('pieza_sale_id'))->first();
    }

    /** La que está lista en el almacén y va a entrar; null si entra una nueva. */
    public function entra(): ?PiezaEquipamiento
    {
        if (! $this->filled('pieza_entra_id')) {
            return null;
        }

        return PiezaEquipamiento::query()
            ->enAlmacen()
            ->where('en_almacen', EstadoPiezaEnAlmacen::Lista)
            ->whereKey($this->integer('pieza_entra_id'))
            ->first();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'pieza_sale_id.required' => 'Elige cuál sale, por su código.',
            'pieza_entra_id.different' => 'El que entra no puede ser el mismo que sale.',
        ];
    }
}
