<?php

namespace App\Services;

use App\Enums\SentidoTramo;
use App\Enums\TipoCarga;
use App\Enums\ZonaRuta;
use App\Models\Factura;
use App\Models\ParadaVuelta;
use App\Models\RetornoVacio;
use App\Models\Ruta;
use App\Models\RutaVuelta;
use App\Models\User;
use App\Models\Viaje;
use App\Models\Vuelta;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Los retornos vacíos que se cobran, de punta a punta.
 *
 * Nacen en el ticket («Regresa vacía»): la ruta de retorno vacío entra al
 * tramo con sus galones y su parada vacía, así el combustible tiene tope. El
 * cobro no tiene GR propia: se cuelga de la próxima GR de la unidad que sale
 * de donde fue a cargar, porque para eso volvió vacía. Y se factura aparte
 * del flete, con los demás retornos vacíos.
 */
class RetornosVacios
{
    /**
     * Anota en el ticket que la unidad regresa vacía y deja el cobro
     * esperando su GR (o colgado, si la GR ya está en el sistema).
     */
    public function registrar(Vuelta $vuelta, Ruta $ruta, CarbonInterface $fecha, ?string $nota = null, ?User $usuario = null): RetornoVacio
    {
        $vacia = collect($ruta->paradas)->first(fn (array $parada): bool => ($parada['tipo_carga'] ?? null) === TipoCarga::Vacio->value);

        if (! $ruta->cobra_retorno_vacio || $vacia === null) {
            throw ValidationException::withMessages(['ruta_id' => "«{$ruta->nombre}» no es una ruta de retorno vacío."]);
        }

        return DB::transaction(function () use ($vuelta, $ruta, $fecha, $nota, $usuario, $vacia): RetornoVacio {
            $ruta->loadMissing(['lineas.punto', 'variantes']);
            $sentido = $ruta->sentido ?? SentidoTramo::Regreso;

            $rutaVuelta = $vuelta->rutas()->create([
                ...RutaVuelta::copiaDe($ruta, null),
                'motivo' => 'Regresa vacía, liberada el '.$fecha->format('d/m/Y').(blank($nota) ? '' : ': '.$nota),
                'sentido' => $sentido,
                'orden' => (int) $vuelta->rutas()->max('orden') + 1,
                'user_id' => $usuario?->id,
            ]);

            $retorno = RetornoVacio::query()->create([
                'vuelta_id' => $vuelta->id,
                'ruta_vuelta_id' => $rutaVuelta->id,
                'tracto_id' => $vuelta->tracto_id,
                'zona_origen' => $vacia['zona_origen'],
                'zona_destino' => $vacia['zona_destino'],
                'fecha' => $fecha->toDateString(),
                'nota' => blank($nota) ? null : $nota,
                'paradas_creadas' => $this->sumarParadas($vuelta, $ruta, $sentido, $fecha),
                'user_id' => $usuario?->id,
            ]);

            $this->colgar($retorno);

            return $retorno;
        });
    }

    /**
     * El recorrido de la ruta entra al ticket al final del tramo: la parada
     * vacía y, si la ruta trae otra carga después (el segundo metálico al
     * Callao), la parada donde irá esa GR.
     *
     * @return list<int>
     */
    private function sumarParadas(Vuelta $vuelta, Ruta $ruta, SentidoTramo $sentido, CarbonInterface $fecha): array
    {
        $orden = (int) $vuelta->paradas()->max('orden');
        $creadas = [];

        foreach ($ruta->paradas as $plantilla) {
            if (blank($plantilla['zona_destino'] ?? null)) {
                continue;
            }

            $vacia = $plantilla['tipo_carga'] === TipoCarga::Vacio->value;

            $creadas[] = $vuelta->paradas()->create([
                'sentido' => $sentido,
                'orden' => ++$orden,
                'zona_origen' => $plantilla['zona_origen'],
                'zona_destino' => $plantilla['zona_destino'],
                'lugar_origen' => $plantilla['lugar_origen'] ?? null,
                'lugar_destino' => $plantilla['lugar_destino'] ?? null,
                'tipo_carga' => $plantilla['tipo_carga'],
                'fecha' => $vacia ? $fecha->toDateString() : null,
            ])->id;
        }

        return $creadas;
    }

    /**
     * Cuelga el retorno de la primera GR de su unidad que sale de donde fue
     * a cargar (si volvió a Juliaca, también la de la mina), desde el día en
     * que la liberaron. Null si esa GR todavía no
     * está en el sistema: sigue esperando.
     */
    public function colgar(RetornoVacio $retorno): ?Viaje
    {
        if ($retorno->estaColgado()) {
            return $retorno->viaje;
        }

        $guia = Viaje::query()
            ->where('tracto_id', $retorno->tracto_id)
            ->where('fecha_traslado', '>=', $retorno->fecha->toDateString())
            ->whereDoesntHave('retornoVacio')
            ->orderBy('fecha_traslado')
            ->orderBy('id')
            ->limit(30)
            ->get()
            ->first(fn (Viaje $viaje): bool => in_array(ZonaRuta::desdeDireccion($viaje->origen), $retorno->zonasDeCarga(), true));

        if ($guia === null) {
            return null;
        }

        $retorno->update(['viaje_id' => $guia->id, 'colgado_at' => now()]);

        return $guia;
    }

    /**
     * Al llegar una GR: si su unidad tenía un retorno vacío esperando la
     * carga de esa zona, se cuelga de ella. Uno por GR, el más antiguo.
     */
    public function alLlegarViaje(Viaje $viaje): ?RetornoVacio
    {
        $zona = ZonaRuta::desdeDireccion($viaje->origen);

        if ($viaje->tracto_id === null || $viaje->anulada_at !== null || $zona === null) {
            return null;
        }

        $retorno = RetornoVacio::query()
            ->esperandoGuia()
            ->where('tracto_id', $viaje->tracto_id)
            ->where('fecha', '<=', $viaje->fecha_traslado->toDateString())
            ->whereIn('zona_destino', RetornoVacio::destinosPagadosDesde($zona))
            ->orderBy('fecha')
            ->orderBy('id')
            ->first();

        $retorno?->update(['viaje_id' => $viaje->id, 'colgado_at' => now()]);

        return $retorno;
    }

    /**
     * Vuelve a intentar con todos los que esperan: para cuando la GR entró
     * sin unidad o se corrigió después.
     *
     * @return Collection<int, RetornoVacio> Los que encontraron su GR.
     */
    public function colgarPendientes(): Collection
    {
        return RetornoVacio::query()
            ->esperandoGuia()
            ->orderBy('fecha')
            ->orderBy('id')
            ->get()
            ->filter(fn (RetornoVacio $retorno): bool => $this->colgar($retorno) !== null)
            ->values();
    }

    /**
     * Saca el retorno del ticket: se equivocaron al marcarlo. Con factura no
     * se quita, y tampoco si el tramo ya tiene combustible autorizado contra
     * sus galones.
     */
    public function quitar(RetornoVacio $retorno): void
    {
        if ($retorno->estaFacturado()) {
            throw ValidationException::withMessages(['retorno' => "Ya está en la factura {$retorno->factura?->numero}: sácalo de la factura antes de quitarlo."]);
        }

        $rutaVuelta = $retorno->rutaVuelta;

        if ($rutaVuelta !== null && $retorno->vuelta->tramoConGastos($rutaVuelta->sentido)) {
            throw ValidationException::withMessages(['retorno' => 'El tramo ya tiene combustible autorizado con este retorno vacío: no se quita. Anula ese combustible antes.']);
        }

        DB::transaction(function () use ($retorno, $rutaVuelta): void {
            ParadaVuelta::query()
                ->whereIn('id', $retorno->paradas_creadas ?? [])
                ->whereDoesntHave('viajes')
                ->get()
                ->each
                ->delete();

            $retorno->delete();
            $rutaVuelta?->delete();
        });
    }

    /**
     * Pone varios retornos en una misma factura. Solo los colgados: sin GR
     * todavía no se sabe a qué carga corresponden.
     *
     * @param  Collection<int, RetornoVacio>  $retornos
     */
    public function facturar(Collection $retornos, Factura $factura): void
    {
        $sinGuia = $retornos->first(fn (RetornoVacio $retorno): bool => ! $retorno->estaColgado());

        if ($sinGuia !== null) {
            throw ValidationException::withMessages(['retornos' => 'Hay retornos vacíos que todavía esperan su guía: se facturan cuando la unidad cargue.']);
        }

        $retornos->each(fn (RetornoVacio $retorno) => $retorno->update(['factura_id' => $factura->id]));
    }

    public function sacarDeLaFactura(RetornoVacio $retorno): void
    {
        $retorno->update(['factura_id' => null]);
    }
}
