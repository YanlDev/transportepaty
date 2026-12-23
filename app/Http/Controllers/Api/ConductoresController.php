<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conductor;
use App\Models\Viaje;
use Illuminate\Http\JsonResponse;

/**
 * Solo lectura, para el Monitor de Flota: el padrón de conductores activos con
 * la última GR de cada uno (qué unidad manejó y qué llevaba). No expone correo
 * ni fecha de nacimiento: al mapa no le hacen falta.
 */
class ConductoresController extends Controller
{
    public function index(): JsonResponse
    {
        // Una sola lectura de las GR, de la más reciente a la más antigua: la
        // primera de cada conductor es su última GR.
        $ultimaGuia = Viaje::query()
            ->with(['clienteDelPadron', 'conductor'])
            ->whereNotNull('conductor_id')
            ->orderByDesc('fecha_traslado')
            ->orderByDesc('id')
            ->get()
            ->unique('conductor_id')
            ->keyBy('conductor_id');

        return response()->json([
            'conductores' => Conductor::query()
                ->where('activo', true)
                ->orderBy('apellidos')
                ->orderBy('nombres')
                ->get()
                ->map(fn (Conductor $conductor): array => [
                    'nombre' => $conductor->nombre_completo,
                    'documento' => $conductor->documento,
                    'licencia' => $conductor->licencia,
                    'categoria_licencia' => $conductor->categoria_licencia,
                    'licencia_vence' => $conductor->licencia_vence?->toDateString(),
                    'telefono' => $conductor->telefono,
                    'telefono_alterno' => $conductor->telefono_alterno,
                    'externo' => (bool) $conductor->externo,
                    'iqbf' => (bool) $conductor->iqbf,
                    'ultima_gr' => ($guia = $ultimaGuia->get($conductor->id)) === null
                        ? null
                        : UnidadesController::datosDeViaje($guia),
                ])
                ->values(),
        ]);
    }
}
