<?php

namespace App\Http\Controllers;

use App\Http\Requests\FacturarRetornosVaciosRequest;
use App\Http\Requests\GuardarRetornoVacioRequest;
use App\Models\CierreDeMes;
use App\Models\Factura;
use App\Models\RetornoVacio;
use App\Models\Vuelta;
use App\Services\RetornosVacios;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Los retornos vacíos que se cobran. Se marcan en el ticket («Regresa
 * vacía») y se facturan desde su propia lista en la cobranza: todos juntos,
 * aparte del flete de la GR de la que cuelgan.
 */
class RetornoVacioController extends Controller
{
    public function __construct(private readonly RetornosVacios $retornos) {}

    /**
     * La lista para facturación: qué retornos vacíos hubo, de qué GR cuelga
     * cada uno y cuáles faltan facturar.
     */
    public function index(): Response
    {
        $this->authorize('viewAny', Factura::class);

        $lista = RetornoVacio::query()
            ->with([
                'vuelta:id,codigo,conductor_id',
                'vuelta.conductor:id,nombres,apellidos',
                'tracto:id,placa',
                'viaje:id,numero_gr,fecha_traslado,tipo_carga,cliente,cliente_id',
                'viaje.clienteDelPadron:id,alias',
                'factura:id,numero,fecha_emision,fecha_pago',
            ])
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get();

        return Inertia::render('contabilidad/retornos-vacios', [
            'retornos' => $lista->map(fn (RetornoVacio $retorno): array => [
                'id' => $retorno->id,
                'fecha' => $retorno->fecha->toDateString(),
                'trayecto' => $retorno->trayecto(),
                'placa' => $retorno->tracto->placa,
                'conductor' => $retorno->vuelta->conductor ? "{$retorno->vuelta->conductor->nombres} {$retorno->vuelta->conductor->apellidos}" : null,
                'ticket' => ['id' => $retorno->vuelta_id, 'codigo' => $retorno->vuelta->codigo],
                'nota' => $retorno->nota,
                'guia' => $retorno->viaje === null ? null : [
                    'numero_gr' => $retorno->viaje->numero_gr,
                    'fecha' => $retorno->viaje->fecha_traslado->toDateString(),
                    'carga' => $retorno->viaje->tipo_carga->label(),
                    'cliente' => $retorno->viaje->clienteDelPadron->alias ?? $retorno->viaje->cliente,
                ],
                'factura' => $retorno->factura === null ? null : [
                    'numero' => $retorno->factura->numero,
                    'fecha_emision' => $retorno->factura->fecha_emision->toDateString(),
                    'pagada' => $retorno->factura->fecha_pago !== null,
                ],
            ])->values()->all(),
            'facturas_sugeridas' => $this->facturasSugeridas(),
            'puede_facturar' => request()->user()?->can('create', Factura::class) ?? false,
        ]);
    }

    /**
     * Las facturas donde puede ir un retorno vacío: las que todavía no
     * cubren ninguna GR (recién subidas) y las que ya llevan otros retornos.
     *
     * @return list<array{numero: string, fecha_emision: string, cliente: string|null, retornos: int}>
     */
    private function facturasSugeridas(): array
    {
        return Factura::query()
            ->whereDoesntHave('viajes')
            ->withCount('retornosVacios')
            ->orderByDesc('fecha_emision')
            ->limit(40)
            ->get(['id', 'numero', 'fecha_emision', 'cliente_razon_social'])
            ->map(fn (Factura $factura): array => [
                'numero' => $factura->numero,
                'fecha_emision' => $factura->fecha_emision->toDateString(),
                'cliente' => $factura->cliente_razon_social,
                'retornos' => (int) $factura->retornos_vacios_count,
            ])
            ->values()
            ->all();
    }

    public function store(GuardarRetornoVacioRequest $request, Vuelta $vuelta): RedirectResponse
    {
        $retorno = $this->retornos->registrar(
            $vuelta,
            $request->ruta(),
            Carbon::parse($request->string('fecha')->toString()),
            $request->string('nota')->squish()->toString() ?: null,
            $request->user(),
        );

        return back()->with('toast', [
            'type' => 'success',
            'message' => $retorno->viaje === null
                ? 'Retorno vacío anotado: el tope del tramo sube y el cobro espera la próxima guía de la unidad.'
                : "Retorno vacío anotado y colgado de la guía {$retorno->viaje->numero_gr}.",
        ]);
    }

    public function destroy(Vuelta $vuelta, RetornoVacio $retorno): RedirectResponse
    {
        $this->authorize('update', $vuelta);

        abort_unless($retorno->vuelta_id === $vuelta->id, 404);

        $this->retornos->quitar($retorno);

        return back()->with('toast', ['type' => 'success', 'message' => 'Retorno vacío quitado del ticket.']);
    }

    public function facturar(FacturarRetornosVaciosRequest $request): RedirectResponse
    {
        $factura = $request->factura();
        CierreDeMes::exigirAbierto("Factura {$factura->numero}", $factura->fecha_emision);

        $retornos = $request->retornos();
        $this->retornos->facturar($retornos, $factura);

        return back()->with('toast', [
            'type' => 'success',
            'message' => $retornos->count() === 1
                ? "1 retorno vacío puesto en la factura {$factura->numero}."
                : "{$retornos->count()} retornos vacíos puestos en la factura {$factura->numero}.",
        ]);
    }

    public function sacarDeLaFactura(RetornoVacio $retorno): RedirectResponse
    {
        $factura = $retorno->factura;

        abort_if($factura === null, 404);

        $this->authorize('update', $factura);
        CierreDeMes::exigirAbierto("Factura {$factura->numero}", $factura->fecha_emision);

        $this->retornos->sacarDeLaFactura($retorno);

        return back()->with('toast', ['type' => 'success', 'message' => "Retorno vacío sacado de la factura {$factura->numero}."]);
    }
}
