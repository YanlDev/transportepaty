<?php

namespace App\Http\Requests;

use App\Models\Factura;
use App\Models\RetornoVacio;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Poner varios retornos vacíos en una misma factura: se facturan juntos,
 * aparte del flete. La factura se dice por su número y ya tiene que estar
 * registrada (subida en PDF o cargada a mano).
 */
class FacturarRetornosVaciosRequest extends FormRequest
{
    private ?Factura $factura = null;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Factura::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'retorno_ids' => ['required', 'array', 'min:1'],
            'retorno_ids.*' => ['integer', 'distinct', 'exists:retornos_vacios,id'],
            'numero_factura' => ['required', 'string', 'max:30'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $encontrada = Factura::conMismoNumero($this->string('numero_factura')->trim()->toString());

                if ($encontrada === null) {
                    $validator->errors()->add('numero_factura', 'Esa factura no está registrada: súbela primero en Facturación.');

                    return;
                }

                if ($encontrada->estaAnulada()) {
                    $validator->errors()->add('numero_factura', "La factura {$encontrada->numero} está anulada.");

                    return;
                }

                $this->factura = Factura::query()->findOrFail($encontrada->id);

                $yaFacturado = $this->retornos()->first(fn (RetornoVacio $retorno): bool => $retorno->estaFacturado() && $retorno->factura_id !== $this->factura->id);

                if ($yaFacturado !== null) {
                    $validator->errors()->add('retorno_ids', "Uno de los retornos ya está en la factura {$yaFacturado->factura?->numero}: sácalo de ahí primero.");
                }
            },
        ];
    }

    public function factura(): Factura
    {
        return $this->factura ?? abort(422);
    }

    /**
     * @return Collection<int, RetornoVacio>
     */
    public function retornos(): Collection
    {
        return RetornoVacio::query()->with('factura:id,numero')->whereKey($this->input('retorno_ids', []))->get();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['retorno_ids' => 'retornos vacíos', 'numero_factura' => 'número de factura'];
    }
}
