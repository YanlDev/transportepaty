<?php

namespace App\Http\Controllers;

use App\Enums\TipoCarga;
use App\Http\Requests\AnularFacturaRequest;
use App\Http\Requests\AsociarFacturaRequest;
use App\Http\Requests\ImportarFacturasRequest;
use App\Http\Requests\PatchFacturaRequest;
use App\Http\Requests\StoreFacturaRequest;
use App\Models\CierreDeMes;
use App\Models\Factura;
use App\Models\Viaje;
use App\Services\ImportadorFactura;
use App\Services\RegistroDeCobros;
use App\Services\RelojOperativo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Emitir, corregir y anular facturas. Facturar es, en la práctica, elegir qué
 * viajes entran: por eso el alta recibe una lista de ids y no un viaje suelto
 * —dos GR de una misma salida se cobran una vez, y una factura quincenal junta
 * diez viajes del mismo cliente—. Un viaje ya facturado puede recibir otra
 * factura: el flete y la estadía, o un cobro partido en dos o tres.
 *
 * Todo se edita desde la propia tabla, celda por celda, así que las
 * correcciones llegan de a un campo por `update()` en vez de como un
 * formulario completo.
 */
class FacturaController extends Controller
{
    public function store(StoreFacturaRequest $request): RedirectResponse
    {
        $this->authorize('create', Factura::class);

        $datos = $request->validated();

        /** @var list<int> $viajeIds */
        $viajeIds = $datos['viaje_ids'];
        unset($datos['viaje_ids']);

        // En una transacción: una factura creada cuyos viajes no quedaron
        // enlazados es peor que no haberla creado — se vería como emitida y
        // los viajes seguirían apareciendo por facturar.
        DB::transaction(function () use ($datos, $viajeIds): void {
            Factura::conMismoNumero($datos['numero'])?->liberarNumero();

            // «Facturado a» nace con el cliente de la GR, que es a quien se
            // le factura casi siempre; si no, se corrige en la celda.
            $primerViaje = Viaje::query()->whereIn('id', $viajeIds)->orderBy('id')->first(['cliente', 'cliente_ruc']);

            $factura = Factura::create([
                'cliente_razon_social' => $primerViaje?->cliente,
                'cliente_ruc' => $primerViaje?->cliente_ruc,
                ...$datos,
                'numero' => Str::upper(trim($datos['numero'])),
                // Sin fecha de emisión explícita se asume hoy: es lo que pasa
                // el 99% de las veces —se registra la factura el día que se
                // emite— y ahorra tocar una celda más. El «hoy» es el de Lima,
                // no el del servidor: una factura cargada a las 20:00 se emite
                // el día que el contador tiene en el calendario, no el
                // siguiente.
                'fecha_emision' => $datos['fecha_emision'] ?? RelojOperativo::hoy(),
                'moneda' => $datos['moneda'] ?? 'PEN',
                // Minsur emite la detracción con céntimos; el resto, redondeada.
                'detraccion_redondeada' => ! Viaje::query()
                    ->whereIn('id', $viajeIds)
                    ->where('cliente_ruc', TipoCarga::RUC_MINSUR)
                    ->exists(),
            ]);

            $factura->viajes()->attach($viajeIds);
        });

        return back()->with('toast', [
            'type' => 'success',
            'message' => count($viajeIds) === 1
                ? 'Factura registrada sobre 1 viaje.'
                : 'Factura registrada sobre '.count($viajeIds).' viajes.',
        ]);
    }

    /**
     * Registra facturas subidas en PDF y las asocia con las GR que citan. El
     * detalle de cada archivo —qué se asoció y qué quedó pendiente— vuelve
     * como `importacion_facturas` para mostrarlo en pantalla: un toast no
     * alcanza para decir por qué una GR no se pudo asociar.
     */
    public function importar(ImportarFacturasRequest $request, ImportadorFactura $importador): RedirectResponse
    {
        $this->authorize('create', Factura::class);

        $resultados = array_map(
            fn ($archivo): array => $importador->importar($archivo),
            $request->file('archivos'),
        );

        Inertia::flash('importacion_facturas', $resultados);

        $reconocidas = count(array_filter($resultados, fn (array $resultado): bool => $resultado['reconocida']));
        $conAlertas = count(array_filter($resultados, fn (array $resultado): bool => $resultado['alertas'] !== []));

        return back()->with('toast', [
            'type' => $conAlertas > 0 ? 'warning' : 'success',
            'message' => ($reconocidas === 1 ? '1 factura registrada.' : "{$reconocidas} facturas registradas.")
                .($conAlertas > 0 ? ' Revisa las alertas.' : ''),
        ]);
    }

    /**
     * Asocia a mano una factura con sus GR, desde la bandeja «Facturas por
     * asociar». Se suman a las que ya tenía, sin sacarle ninguna.
     */
    public function asociar(AsociarFacturaRequest $request, Factura $factura): RedirectResponse
    {
        $this->authorize('update', $factura);
        CierreDeMes::exigirAbierto("Factura {$factura->numero}", $factura->fecha_emision);

        $viajes = $request->viajes();

        $factura->viajes()->syncWithoutDetaching($viajes->pluck('id')->all());

        return back()->with('toast', [
            'type' => 'success',
            'message' => $viajes->count() === 1
                ? "Factura {$factura->numero} asociada a 1 GR."
                : "Factura {$factura->numero} asociada a {$viajes->count()} GR.",
        ]);
    }

    /**
     * Guarda una celda. Llega solo el campo tocado, así que se escribe
     * exactamente lo validado y nada más: pisar el resto con valores por
     * defecto borraría lo que otra celda acaba de guardar.
     */
    public function update(PatchFacturaRequest $request, Factura $factura): RedirectResponse
    {
        $this->authorize('update', $factura);

        $datos = $request->validated();

        // El precio por GR se guarda como el valor de toda la factura: es la
        // cifra de la que salen el IGV, el total y lo que suma en los totales.
        if (array_key_exists('monto_por_viaje', $datos)) {
            $porViaje = $datos['monto_por_viaje'];
            unset($datos['monto_por_viaje']);

            $datos['monto'] = $porViaje === null
                ? null
                : round((float) $porViaje * $factura->viajes()->count(), 2);
        }

        // Borrar el total es borrar el flete: el valor sale del total y sin él
        // no queda cifra de la que partir.
        if (array_key_exists('total', $datos) && $datos['total'] === null) {
            $datos['monto'] = null;
        }

        if (array_key_exists('numero', $datos)) {
            $datos['numero'] = Str::upper(trim($datos['numero']));

            // El número de una anulada se puede tomar: es la misma factura,
            // cargada bien esta vez.
            Factura::conMismoNumero($datos['numero'], $factura->id)?->liberarNumero();
        }

        // La fecha de pago, la cuenta y el N° de operación ya no se escriben
        // en la factura: son el cobro, y la factura los toma de él.
        $cobro = array_intersect_key($datos, array_flip(['fecha_pago', 'cuenta_bancaria_id', 'numero_operacion']));
        $datos = array_diff_key($datos, $cobro);

        // La detracción no es fillable: se escribe a mano solo por acá, y
        // borrarla devuelve el cálculo.
        if (array_key_exists('detraccion', $datos)) {
            $detraccion = $datos['detraccion'];
            unset($datos['detraccion']);

            $factura->forceFill($detraccion === null
                ? ['detraccion_manual' => false]
                : ['detraccion' => $detraccion, 'detraccion_manual' => true]);
        }

        DB::transaction(function () use ($factura, $datos, $cobro, $request): void {
            $factura->update($datos);

            if ($cobro !== []) {
                app(RegistroDeCobros::class)->desdeLaFactura($factura->fresh(), $cobro, $request->user());
            }
        });

        return back();
    }

    /**
     * Anula la factura, con su motivo. No se borra: queda en «Facturas
     * anuladas» y sus viajes vuelven a estar por facturar, que es lo que se
     * busca al anular una emitida por error.
     */
    public function anular(AnularFacturaRequest $request, Factura $factura): RedirectResponse
    {
        $this->authorize('anular', $factura);

        $factura->anular($request->string('motivo')->trim()->toString(), $request->user());

        return back()->with('toast', [
            'type' => 'success',
            'message' => "Factura {$factura->numero} anulada.",
        ]);
    }

    /**
     * Deshace una anulación hecha por error: la factura vuelve a la cobranza
     * con las GR que cobraba.
     */
    public function restaurar(Factura $factura): RedirectResponse
    {
        $this->authorize('restaurar', $factura);

        $perdidas = $factura->restaurar();

        return back()->with('toast', [
            'type' => 'success',
            'message' => $perdidas > 0
                ? "Factura {$factura->numero} restaurada. {$perdidas} de sus GR ya no están vigentes y no volvieron."
                : "Factura {$factura->numero} restaurada.",
        ]);
    }

    /**
     * Saca un viaje de una de sus facturas sin tocar la factura, los demás
     * viajes que cubre ni las otras facturas del viaje. Es la corrección de
     * haber metido una GR de más en el grupo.
     */
    public function desvincular(Factura $factura, Viaje $viaje): RedirectResponse
    {
        $this->authorize('update', $factura);

        abort_unless($factura->viajes()->whereKey($viaje->id)->exists(), 404);
        CierreDeMes::exigirAbierto("Factura {$factura->numero}", $factura->fecha_emision);

        // Si era la última GR, la factura no se anula: pasa a la bandeja
        // «Facturas por asociar», desde donde se le asignan las correctas o se
        // anula a propósito.
        $factura->viajes()->detach($viaje->id);

        return back()->with('toast', [
            'type' => 'success',
            'message' => "La GR {$viaje->numero_gr} salió de la factura {$factura->numero}.",
        ]);
    }
}
