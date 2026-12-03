<?php

namespace App\Http\Requests;

use App\Models\Ruta;
use App\Models\Vuelta;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * «Regresa vacía»: el cliente liberó la unidad sin carga y la manda a cargar
 * otra vez. Lo marca quien programa, en el ticket que la unidad tiene abierto.
 */
class GuardarRetornoVacioRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Vuelta $vuelta */
        $vuelta = $this->route('vuelta');

        return $this->user()?->can('update', $vuelta) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ruta_id' => ['required', 'integer', Rule::exists('rutas', 'id')->where('activa', true)->where('cobra_retorno_vacio', true)],
            'fecha' => ['required', 'date', 'before_or_equal:today'],
            'nota' => ['nullable', 'string', 'max:180'],
        ];
    }

    public function ruta(): Ruta
    {
        return Ruta::query()->with(['lineas.punto', 'variantes'])->findOrFail($this->integer('ruta_id'));
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['ruta_id' => 'trayecto', 'fecha' => 'fecha de liberación'];
    }
}
