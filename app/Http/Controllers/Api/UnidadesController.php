<?php

namespace App\Http\Controllers\Api;

use App\Enums\EstadoVuelta;
use App\Http\Controllers\Controller;
use App\Models\Vehiculo;
use App\Models\Viaje;
use App\Models\Vuelta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * Solo lectura, para el Monitor de Flota: qué está haciendo una unidad según
 * el ERP (su ticket abierto y las GR que lleva), para cruzarlo con el GPS.
 */
class UnidadesController extends Controller
{
    /**
     * Una unidad por placa, con o sin guion (`BJF934` encuentra `BJF-934`).
     */
    public function show(string $placa): JsonResponse
    {
        $normalizada = self::normalizar($placa);

        $vehiculo = Vehiculo::query()
            ->whereRaw("upper(replace(replace(placa, '-', ''), ' ', '')) = ?", [$normalizada])
            ->first();

        if ($vehiculo === null) {
            return response()->json(['message' => "La placa {$placa} no está en Transpaty."], 404);
        }

        $vuelta = self::abiertas()
            ->where(fn (Builder $query) => $query->where('tracto_id', $vehiculo->id)->orWhere('carreta_id', $vehiculo->id))
            ->orderByDesc('inicio')
            ->first();

        // La última GR manda: dice qué lleva y quién maneja hoy, aunque el
        // ticket esté desactualizado.
        $ultimoViaje = Viaje::query()
            ->with(['clienteDelPadron', 'conductor'])
            ->where(fn (Builder $query) => $query->where('tracto_id', $vehiculo->id)->orWhere('carreta_id', $vehiculo->id))
            ->orderByDesc('fecha_traslado')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'vehiculo' => [
                'placa' => $vehiculo->placa,
                'tipo' => $vehiculo->tipo->value,
                'marca' => $vehiculo->marca,
                'modelo' => $vehiculo->modelo,
                'estado' => $vehiculo->estado->value,
                'caja' => $vehiculo->caja?->value,
            ],
            'vuelta' => $vuelta === null ? null : self::datosDeVuelta($vuelta),
            'ultimo_viaje' => $ultimoViaje === null ? null : self::datosDeViaje($ultimoViaje),
        ]);
    }

    /**
     * Todos los tickets programados o en curso, para cruzarlos de una vez con
     * las posiciones de toda la flota.
     */
    public function vueltasAbiertas(): JsonResponse
    {
        return response()->json([
            'vueltas' => self::abiertas()->orderBy('inicio')->get()->map(self::datosDeVuelta(...))->values(),
        ]);
    }

    /**
     * Todos los vehículos con su tipo de caja, para agrupar la flota del
     * monitor (la caja solo aplica a tractos; en carretas viene null).
     */
    public function vehiculos(): JsonResponse
    {
        // Una sola lectura de las GR, de la más reciente a la más antigua: la
        // primera de cada vehículo es su última GR.
        $guias = Viaje::query()
            ->with(['clienteDelPadron', 'conductor'])
            ->orderByDesc('fecha_traslado')
            ->orderByDesc('id')
            ->get();
        $delTracto = $guias->whereNotNull('tracto_id')->unique('tracto_id')->keyBy('tracto_id');
        $deLaCarreta = $guias->whereNotNull('carreta_id')->unique('carreta_id')->keyBy('carreta_id');

        return response()->json([
            'vehiculos' => Vehiculo::query()
                ->orderBy('placa')
                ->get(['id', 'placa', 'tipo', 'caja', 'marca', 'modelo', 'estado'])
                ->map(fn (Vehiculo $vehiculo): array => [
                    'placa' => $vehiculo->placa,
                    'tipo' => $vehiculo->tipo->value,
                    'caja' => $vehiculo->caja?->value,
                    'marca' => $vehiculo->marca,
                    'modelo' => $vehiculo->modelo,
                    'estado' => $vehiculo->estado->value,
                    'ultima_gr' => ($guia = $delTracto->get($vehiculo->id) ?? $deLaCarreta->get($vehiculo->id)) === null
                        ? null
                        : self::datosDeViaje($guia),
                ])
                ->values(),
        ]);
    }

    /**
     * @return Builder<Vuelta>
     */
    private static function abiertas(): Builder
    {
        return Vuelta::query()
            ->with(['tracto', 'carreta', 'conductor', 'paradas.viajes.clienteDelPadron', 'rutas'])
            ->whereIn('estado', [EstadoVuelta::Programada, EstadoVuelta::EnCurso]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function datosDeVuelta(Vuelta $vuelta): array
    {
        return [
            'codigo' => $vuelta->codigo,
            'estado' => $vuelta->estado->value,
            'etapa' => $vuelta->etapa(),
            'tipo' => $vuelta->tipo->value,
            'inicio' => $vuelta->inicio?->toDateString(),
            'llegada_prevista' => $vuelta->llegadaPrevista()?->toDateString(),
            'tracto' => $vuelta->tracto->placa,
            'carreta' => $vuelta->carreta?->placa,
            'conductor' => $vuelta->conductor === null ? null : [
                'nombre' => $vuelta->conductor->nombre_completo,
                'telefono' => $vuelta->conductor->telefono,
            ],
            'viajes' => $vuelta->paradas
                ->flatMap(fn ($parada) => $parada->viajes)
                ->sortBy(fn (Viaje $viaje): string => $viaje->fecha_traslado->toDateString().'#'.$viaje->id)
                ->map(self::datosDeViaje(...))
                ->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function datosDeViaje(Viaje $viaje): array
    {
        return [
            'numero_gr' => $viaje->numero_gr,
            'fecha_traslado' => $viaje->fecha_traslado->toDateString(),
            'origen' => $viaje->origen,
            'destino' => $viaje->destino,
            'ciudad_origen' => $viaje->ciudadOrigen(),
            'ciudad_destino' => $viaje->ciudadDestino(),
            'cliente' => $viaje->nombreCliente(),
            'peso' => (float) $viaje->peso,
            'unidad_peso' => $viaje->unidad_peso,
            // Lo que se lleva: el tipo (la GR no trae la descripción del bien en un campo propio).
            'carga' => [
                'tipo' => $viaje->tipo_carga->value,
                'nombre' => $viaje->tipo_carga->label(),
            ],
            'bienes_fiscalizados' => $viaje->bienes_fiscalizados,
            'remitente' => $viaje->remitente,
            'destinatario' => $viaje->destinatario,
            'guias_remitente' => collect($viaje->guias_remitente ?? [])->pluck('numero')->filter()->values(),
            'placa_tracto' => $viaje->placa_tracto,
            'placa_carreta' => $viaje->placa_carreta,
            'conductor' => $viaje->conductor_nombre,
            'conductor_telefono' => $viaje->conductor?->telefono,
        ];
    }

    private static function normalizar(string $placa): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $placa) ?? '');
    }
}
