<?php

namespace App\Http\Controllers;

use App\Enums\TipoVehiculo;
use App\Http\Requests\StoreAcopleRequest;
use App\Models\ConteoEquipamiento;
use App\Models\Vehiculo;
use App\Services\AcoplesDeUnidades;
use App\Services\AlertasDeEquipamiento;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;

/**
 * Acoplar: decir con qué carreta y con qué conductor anda un tracto. Lo
 * hace quien levanta el equipamiento, porque es a ese conjunto al que se le
 * entrega.
 */
class AcopleController extends Controller
{
    public function store(StoreAcopleRequest $request, Vehiculo $vehiculo, AcoplesDeUnidades $acoples, AlertasDeEquipamiento $alertas): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        abort_unless($vehiculo->tipo === TipoVehiculo::Tracto, 404);

        $datos = $request->validated();
        $pendienteAntes = $alertas->pendienteDe($vehiculo);

        $acople = $acoples->cambiar(
            $vehiculo,
            isset($datos['carreta_id']) ? (int) $datos['carreta_id'] : null,
            isset($datos['conductor_id']) ? (int) $datos['conductor_id'] : null,
            CarbonImmutable::parse($datos['desde']),
            $datos['nota'] ?? null,
            $request->user()?->id,
        )?->load(['carreta:id,placa', 'conductor:id,nombres,apellidos']);

        $alertas->unidadAcoplada($vehiculo, $pendienteAntes, $request->user());

        return back()->with('toast', [
            'type' => 'success',
            'message' => $acople === null
                ? "{$vehiculo->placa} quedó sin carreta ni conductor."
                : "{$vehiculo->placa} queda con ".collect([
                    $acople->carreta_id === null ? 'sin carreta' : "la carreta {$acople->carreta?->placa}",
                    $acople->conductor_id === null ? 'sin conductor' : $acople->conductor?->nombre_completo,
                ])->join(' y ').'.',
        ]);
    }
}
