<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreGastoOrdenRequest;
use App\Models\GastoOrden;
use App\Models\OrdenTrabajo;
use App\Services\FileUploadService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Los gastos manuales de una orden: la contingencia para lo que se pagó sin
 * pedido de servicio. Solo documentan el trabajo; no tocan el almacén, los
 * pedidos ni el costo de la orden.
 */
class GastoOrdenController extends Controller
{
    public function store(StoreGastoOrdenRequest $request, OrdenTrabajo $orden, FileUploadService $subidas): RedirectResponse
    {
        $this->authorize('update', $orden);

        DB::transaction(function () use ($request, $orden, $subidas): void {
            $gasto = $orden->gastos()->create([
                'descripcion' => trim($request->string('descripcion')->toString()),
                'proveedor' => $request->filled('proveedor') ? trim($request->string('proveedor')->toString()) : null,
                'numero_comprobante' => $request->filled('numero_comprobante') ? mb_strtoupper(trim($request->string('numero_comprobante')->toString())) : null,
                'monto' => $request->input('monto'),
                // Se escribe en hora de Lima; se guarda en UTC.
                'fecha' => CarbonImmutable::parse($request->string('fecha')->toString(), config('app.business_timezone'))->utc(),
                'user_id' => $request->user()?->id,
            ]);

            foreach ($request->file('comprobantes', []) as $indice => $archivo) {
                $subidas->guardar($gasto, $archivo, 'comprobantes', "comprobantes.{$indice}");
            }
        });

        return back()->with('toast', ['type' => 'success', 'message' => 'Gasto anotado en la orden.']);
    }

    public function destroy(OrdenTrabajo $orden, GastoOrden $gasto): RedirectResponse
    {
        $this->authorize('update', $orden);

        abort_unless($gasto->orden_trabajo_id === $orden->id, 404);

        $gasto->delete();

        return back()->with('toast', ['type' => 'success', 'message' => 'Gasto quitado de la orden.']);
    }
}
