<?php

namespace App\Http\Controllers;

use App\Enums\Permiso;
use App\Models\OrdenTrabajo;
use App\Models\Viaje;
use App\Services\RelojOperativo;
use App\Services\ResumenTablero;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(private readonly ResumenTablero $resumen) {}

    public function index(Request $request): Response|RedirectResponse
    {
        // El mecánico no tiene tablero: su inicio son sus órdenes.
        $usuario = $request->user();

        if ($usuario !== null && $usuario->cannot('ver-tablero') && $usuario->can('verAsignadas', OrdenTrabajo::class)) {
            return to_route('mis-ordenes.index');
        }

        // Quien solo mira los viajes o solo pide vales de gasto (Seguridad,
        // Centro de Control, TI) tampoco tiene tablero: entra a lo suyo.
        if ($usuario !== null && $usuario->cannot('ver-tablero')) {
            foreach ([[Permiso::ViajesVer, 'viajes.index'], [Permiso::GastosSolicitar, 'gastos.index'], [Permiso::GastosVer, 'gastos.index']] as [$permiso, $ruta]) {
                if ($usuario->checkPermissionTo($permiso)) {
                    return to_route($ruta);
                }
            }
        }

        $this->authorize('ver-tablero');

        $rango = $this->rangoPedido($request);

        // El resumen se calcula una sola vez y solo si alguna de sus partes
        // se pide.
        $calculado = null;
        $resumen = function () use (&$calculado, $rango): array {
            return $calculado ??= $this->resumen->paraElRango($rango['desde'], $rango['hasta']);
        };

        return Inertia::render('dashboard', [
            'rango' => $rango,
            ...collect(ResumenTablero::PARTES)
                ->mapWithKeys(fn (string $parte): array => [$parte => fn (): mixed => $resumen()[$parte]])
                ->all(),
            'metaConcentrado' => fn (): mixed => $this->resumen->metaConcentrado($rango['mes']),
        ]);
    }

    /**
     * El mes que se está mirando: el que llega en `mes=2026-09` si es uno de
     * los ofrecidos, y si no el mes en curso. Todo el tablero —gráficos y
     * meta— lee ese mes.
     *
     * Se queda en el controlador —y no en el servicio— porque es lo único de
     * todo el tablero que sale de la petición.
     *
     * @return array{desde: string, hasta: string, mes: string, meses: list<array{valor: string, label: string}>}
     */
    private function rangoPedido(Request $request): array
    {
        $meses = $this->mesesElegibles(RelojOperativo::fechaDeHoy());
        $mes = $request->string('mes')->value();
        $mes = in_array($mes, array_column($meses, 'valor'), true) ? $mes : $meses[0]['valor'];
        $inicio = CarbonImmutable::parse("{$mes}-01");

        return [
            'desde' => $inicio->startOfMonth()->toDateString(),
            'hasta' => $inicio->endOfMonth()->toDateString(),
            'mes' => $mes,
            'meses' => $meses,
        ];
    }

    /**
     * Del mes en curso hacia atrás hasta el primer mes con viajes: un mes
     * anterior a eso no tiene nada que mostrar.
     *
     * @return list<array{valor: string, label: string}>
     */
    private function mesesElegibles(CarbonImmutable $hoy): array
    {
        $primerViaje = Viaje::query()->min('fecha_traslado');
        $desde = $primerViaje === null
            ? $hoy->startOfMonth()
            : CarbonImmutable::parse($primerViaje)->startOfMonth();

        $meses = [];

        for ($mes = $hoy->startOfMonth(); $mes->gte($desde); $mes = $mes->subMonth()) {
            $meses[] = [
                'valor' => $mes->format('Y-m'),
                'label' => ucfirst($mes->settings(['locale' => 'es'])->translatedFormat('F Y')),
            ];
        }

        return $meses;
    }
}
