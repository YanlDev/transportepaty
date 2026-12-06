<?php

namespace App\Http\Controllers;

use App\Enums\EstadoPiezaEnAlmacen;
use App\Http\Requests\CambiarPiezaRequest;
use App\Http\Requests\RecargarPiezaRequest;
use App\Http\Requests\UpdatePiezaEquipamientoRequest;
use App\Models\ConteoEquipamiento;
use App\Models\ItemEquipamiento;
use App\Models\PiezaEquipamiento;
use App\Models\Vehiculo;
use App\Services\EquipamientoDeUnidades;
use App\Services\PiezasDeEquipamiento;
use App\Services\RecargasDeEquipamiento;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Las piezas de equipamiento con código propio: ponerle código a la que
 * llegó sin él (del almacén o de otra unidad), anotar sus datos, cambiarla
 * por una recargada y anotar su recarga.
 */
class PiezaEquipamientoController extends Controller
{
    /**
     * Les pone código a las piezas de un ítem que la unidad tiene y todavía
     * no están identificadas.
     */
    public function store(Request $request, Vehiculo $vehiculo, EquipamientoDeUnidades $equipamiento, PiezasDeEquipamiento $piezas): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        $datos = $request->validate([
            'item_equipamiento_id' => ['required', 'integer', Rule::exists('items_equipamiento', 'id')->where('activo', true)->where('por_pieza', true)],
            'pieza_equipamiento_id' => ['nullable', 'integer'],
        ], [
            'item_equipamiento_id.exists' => 'Ese ítem no se lleva pieza por pieza.',
        ]);

        $item = ItemEquipamiento::query()->whereKey($datos['item_equipamiento_id'])->sole();
        // En cada fierro de la unidad: el tracto y la carreta que jala.
        $fila = collect($equipamiento->paraVehiculo($vehiculo)['items'])->firstWhere('id', $item->id);
        $partes = collect(array_filter($fila['partes'] ?? []));
        $fierros = Vehiculo::query()->whereKey($partes->pluck('vehiculo_id'))->get()->keyBy('id');

        if (isset($datos['pieza_equipamiento_id'])) {
            return $this->traerDelAlmacen($vehiculo, $item, $partes, (int) $datos['pieza_equipamiento_id']);
        }

        $nuevas = $partes->flatMap(fn (array $parte) => $piezas->identificar($fierros[$parte['vehiculo_id']], $item, $parte['asignado'], userId: $request->user()?->id));

        return back()->with('toast', $nuevas->isEmpty()
            ? ['type' => 'warning', 'message' => "Todas las piezas de {$item->nombre} de {$vehiculo->placa} ya tienen código."]
            : ['type' => 'success', 'message' => 'Código nuevo: '.$nuevas->pluck('codigo')->join(', ').'. Márcalo en la pieza.']);
    }

    /**
     * Lo que el almacén le entregó a la unidad es una pieza que otra había
     * devuelto: ya tiene código, así que se le pone ese y no uno nuevo.
     *
     * @param  Collection<string, array{vehiculo_id: int, asignado: int, con_historial: bool}>  $partes  los fierros de la unidad que tienen el ítem (tracto y carreta)
     */
    private function traerDelAlmacen(Vehiculo $vehiculo, ItemEquipamiento $item, Collection $partes, int $piezaId): RedirectResponse
    {
        $pieza = PiezaEquipamiento::query()
            ->enAlmacen()
            ->where('en_almacen', EstadoPiezaEnAlmacen::Lista)
            ->where('item_equipamiento_id', $item->id)
            ->whereKey($piezaId)
            ->first();

        if ($pieza === null) {
            throw ValidationException::withMessages(['pieza_equipamiento_id' => 'Esa pieza ya no está en el almacén, o todavía no está lista para entregar.']);
        }

        $conCodigo = PiezaEquipamiento::query()
            ->enUso()
            ->where('item_equipamiento_id', $item->id)
            ->whereIn('vehiculo_id', $partes->pluck('vehiculo_id'))
            ->selectRaw('vehiculo_id, count(*) as cuantas')
            ->groupBy('vehiculo_id')
            ->pluck('cuantas', 'vehiculo_id');

        // El fierro de la unidad al que le llegó una sin código.
        $parte = $partes->first(fn (array $parte): bool => $parte['asignado'] > (int) ($conCodigo[$parte['vehiculo_id']] ?? 0));

        if ($parte === null) {
            throw ValidationException::withMessages(['pieza_equipamiento_id' => "Todas las piezas de {$item->nombre} de {$vehiculo->placa} ya tienen código."]);
        }

        $pieza->update(['vehiculo_id' => $parte['vehiculo_id'], 'en_almacen' => null]);

        return back()->with('toast', ['type' => 'success', 'message' => "{$pieza->codigo} queda en {$vehiculo->placa}."]);
    }

    /**
     * El cambio de extintor: sale el de la unidad (al almacén, por recargar)
     * y entra uno listo, o uno nuevo del stock, en un solo paso.
     */
    public function cambiar(CambiarPiezaRequest $request, Vehiculo $vehiculo, RecargasDeEquipamiento $recargas): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        $sale = $request->sale();
        abort_if($sale === null, 404);

        $entra = $recargas->cambiar($vehiculo, $sale, $request->entra(), [
            'fecha' => $request->validated('fecha'),
            // Si no se dice otra cosa, el que sale va a recarga.
            'para_recargar' => $request->boolean('para_recargar', true),
            'vence_el' => $request->validated('vence_el'),
            'motivo' => $request->validated('motivo'),
        ], $request->user());

        return back()->with('toast', [
            'type' => 'success',
            'message' => "{$vehiculo->placa}: sale {$sale->codigo} y entra {$entra->codigo}.",
        ]);
    }

    /**
     * El extintor que se recargó y volvió a la misma unidad.
     */
    public function recargar(RecargarPiezaRequest $request, PiezaEquipamiento $pieza, RecargasDeEquipamiento $recargas): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        abort_unless($pieza->vehiculo_id !== null && $pieza->baja_at === null && $pieza->item->se_recarga, 404);

        $datos = $request->validated();

        $recargas->enLaUnidad(
            $pieza,
            $datos['proveedor'],
            $datos['fecha'],
            $datos['vence_el'],
            isset($datos['costo']) ? (float) $datos['costo'] : null,
            $request->user()?->id,
        );

        return back()->with('toast', ['type' => 'success', 'message' => "Recarga de {$pieza->codigo} anotada."]);
    }

    public function update(UpdatePiezaEquipamientoRequest $request, PiezaEquipamiento $pieza): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        $pieza->update($request->validated());

        return back()->with('toast', ['type' => 'success', 'message' => "{$pieza->codigo} guardado."]);
    }
}
