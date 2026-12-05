<?php

namespace App\Services;

use App\Enums\TipoVehiculo;
use App\Models\Acople;
use App\Models\Conductor;
use App\Models\Vehiculo;
use App\Models\Vuelta;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * La unidad como conjunto: qué carreta y qué conductor lleva cada tracto.
 *
 * Un cambio no pisa nada: cierra el acople que regía y abre otro, y de ahí
 * sale el historial de conductores y carretas con sus fechas. Como una
 * carreta y un conductor solo pueden estar en una unidad a la vez, llevarlos
 * a otra los saca de la que estaban, y eso también queda en el historial de
 * aquella.
 *
 * Lo único que sí se corrige en el sitio es lo del mismo día: acoplar mal y
 * arreglarlo enseguida no deja un tramo de cero días.
 *
 * @phpstan-type AcopleDeUnidad array{
 *     id: int,
 *     tracto: array{id: int, placa: string},
 *     carreta: array{id: int, placa: string}|null,
 *     conductor: array{id: int, nombre: string}|null,
 *     desde: string,
 *     hasta: string|null,
 *     nota: string|null,
 *     usuario: string|null,
 * }
 */
class AcoplesDeUnidades
{
    /**
     * Los que rigen hoy, por id de tracto.
     *
     * @return Collection<int, Acople>
     */
    public function vigentes(): Collection
    {
        return Acople::query()
            ->vigentes()
            ->with(['tracto:id,placa', 'carreta:id,placa', 'conductor:id,nombres,apellidos'])
            ->get()
            ->keyBy('tracto_id');
    }

    /**
     * El acople en el que la unidad está hoy: el suyo si es un tracto, el
     * del tracto que la jala si es una carreta.
     */
    public function vigenteDe(Vehiculo $unidad): ?Acople
    {
        return Acople::query()
            ->vigentes()
            ->where($this->columnaDe($unidad), $unidad->id)
            ->with(['tracto:id,placa', 'carreta:id,placa', 'conductor:id,nombres,apellidos', 'user:id,name'])
            ->first();
    }

    /**
     * Los acoples vigentes que un cambio toca: el del tracto y los de las
     * unidades de las que saldrían la carreta o el conductor.
     *
     * @return Collection<int, Acople>
     */
    public function afectados(Vehiculo $tracto, ?int $carretaId, ?int $conductorId): Collection
    {
        return Acople::query()
            ->vigentes()
            ->where(function ($query) use ($tracto, $carretaId, $conductorId): void {
                $query->where('tracto_id', $tracto->id);

                if ($carretaId !== null) {
                    $query->orWhere('carreta_id', $carretaId);
                }

                if ($conductorId !== null) {
                    $query->orWhere('conductor_id', $conductorId);
                }
            })
            ->with(['tracto:id,placa', 'carreta:id,placa', 'conductor:id,nombres,apellidos'])
            ->get();
    }

    /**
     * Deja al tracto con esa carreta y ese conductor desde ese día. Sin
     * ninguno de los dos, el tracto queda suelto.
     */
    public function cambiar(Vehiculo $tracto, ?int $carretaId, ?int $conductorId, CarbonInterface $desde, ?string $nota = null, ?int $userId = null): ?Acople
    {
        return DB::transaction(function () use ($tracto, $carretaId, $conductorId, $desde, $nota, $userId): ?Acople {
            $afectados = $this->afectados($tracto, $carretaId, $conductorId);

            // Primero se sueltan de donde estaban: no pueden estar en dos.
            foreach ($afectados->where('tracto_id', '!=', $tracto->id) as $otro) {
                $seVaLaCarreta = $carretaId !== null && $otro->carreta_id === $carretaId;
                $seVaElConductor = $conductorId !== null && $otro->conductor_id === $conductorId;

                $this->reemplazar(
                    $otro,
                    $otro->tracto_id,
                    $seVaLaCarreta ? null : $otro->carreta_id,
                    $seVaElConductor ? null : $otro->conductor_id,
                    $desde,
                    collect([
                        $seVaLaCarreta ? "la carreta {$otro->carreta?->placa}" : null,
                        $seVaElConductor ? $otro->conductor?->nombre_completo : null,
                    ])->filter()->join(' y ')." pasó a {$tracto->placa}",
                    $userId,
                );
            }

            return $this->reemplazar($afectados->firstWhere('tracto_id', $tracto->id), $tracto->id, $carretaId, $conductorId, $desde, $nota, $userId);
        });
    }

    /**
     * Lo que proponer al acoplar por primera vez: la carreta y el conductor
     * del último ticket del tracto, si siguen en el padrón y no están ya en
     * otra unidad.
     *
     * @return array{carreta_id: int|null, conductor_id: int|null}
     */
    public function propuesta(Vehiculo $tracto): array
    {
        $ultima = Vuelta::query()
            ->where('tracto_id', $tracto->id)
            ->orderByDesc('inicio')
            ->orderByDesc('id')
            ->first(['id', 'carreta_id', 'conductor_id']);

        $ocupados = Acople::query()->vigentes()->where('tracto_id', '!=', $tracto->id)->get(['carreta_id', 'conductor_id']);

        $carretaId = $ultima?->carreta_id;
        $conductorId = $ultima?->conductor_id;

        return [
            'carreta_id' => $carretaId !== null
                && ! $ocupados->contains('carreta_id', $carretaId)
                && Vehiculo::query()->whereKey($carretaId)->where('tipo', TipoVehiculo::Carreta)->exists()
                    ? $carretaId : null,
            'conductor_id' => $conductorId !== null
                && ! $ocupados->contains('conductor_id', $conductorId)
                && Conductor::query()->whereKey($conductorId)->where('activo', true)->exists()
                    ? $conductorId : null,
        ];
    }

    /**
     * Los acoples por los que pasó la unidad, del más reciente al más
     * antiguo: los del tracto, o los de los tractos que jalaron a la carreta.
     *
     * @return list<AcopleDeUnidad>
     */
    public function historialDe(Vehiculo $unidad): array
    {
        return array_values(Acople::query()
            ->where($this->columnaDe($unidad), $unidad->id)
            ->with(['tracto:id,placa', 'carreta:id,placa', 'conductor:id,nombres,apellidos', 'user:id,name'])
            ->orderByDesc('desde')
            ->orderByDesc('id')
            ->limit(60)
            ->get()
            ->map(fn (Acople $acople): array => $this->presentar($acople))
            ->all());
    }

    /**
     * @return AcopleDeUnidad
     */
    public function presentar(Acople $acople): array
    {
        return [
            'id' => $acople->id,
            'tracto' => ['id' => $acople->tracto_id, 'placa' => $acople->tracto->placa],
            'carreta' => $acople->carreta === null ? null : ['id' => $acople->carreta->id, 'placa' => $acople->carreta->placa],
            'conductor' => $acople->conductor === null ? null : ['id' => $acople->conductor->id, 'nombre' => $acople->conductor->nombre_completo],
            'desde' => $acople->desde->toDateString(),
            'hasta' => $acople->hasta?->toDateString(),
            'nota' => $acople->nota,
            'usuario' => $acople->user?->name,
        ];
    }

    /**
     * Las carretas y los conductores que se pueden elegir, cada uno con la
     * placa del tracto con el que está hoy (si está con alguno).
     *
     * @return array{
     *     carretas: list<array{id: int, placa: string, con: string|null}>,
     *     conductores: list<array{id: int, nombre: string, con: string|null}>,
     * }
     */
    public function opciones(): array
    {
        $vigentes = $this->vigentes();
        $porCarreta = $vigentes->whereNotNull('carreta_id')->keyBy('carreta_id');
        $porConductor = $vigentes->whereNotNull('conductor_id')->keyBy('conductor_id');

        return [
            'carretas' => array_values(Vehiculo::query()
                ->where('tipo', TipoVehiculo::Carreta)
                ->orderBy('placa')
                ->get(['id', 'placa'])
                ->map(fn (Vehiculo $carreta): array => [
                    'id' => $carreta->id,
                    'placa' => $carreta->placa,
                    'con' => $porCarreta->get($carreta->id)?->tracto->placa,
                ])
                ->all()),
            'conductores' => array_values(Conductor::query()
                ->where('activo', true)
                ->orderBy('apellidos')
                ->orderBy('nombres')
                ->get(['id', 'nombres', 'apellidos'])
                ->map(fn (Conductor $conductor): array => [
                    'id' => $conductor->id,
                    'nombre' => $conductor->nombre_completo,
                    'con' => $porConductor->get($conductor->id)?->tracto->placa,
                ])
                ->all()),
        ];
    }

    /**
     * Cierra el acople que regía y abre el nuevo. Si el que regía es de ese
     * mismo día, se corrige en el sitio; si el nuevo queda sin carreta ni
     * conductor, no se abre ninguno.
     */
    private function reemplazar(?Acople $vigente, int $tractoId, ?int $carretaId, ?int $conductorId, CarbonInterface $desde, ?string $nota, ?int $userId): ?Acople
    {
        $suelto = $carretaId === null && $conductorId === null;
        $datos = ['carreta_id' => $carretaId, 'conductor_id' => $conductorId, 'nota' => $nota, 'user_id' => $userId];

        if ($vigente !== null && $vigente->desde->toDateString() === $desde->toDateString()) {
            if ($suelto) {
                $vigente->delete();

                return null;
            }

            $vigente->update($datos);

            return $vigente;
        }

        $vigente?->update(['hasta' => $desde->toDateString()]);

        return $suelto ? null : Acople::create(['tracto_id' => $tractoId, 'desde' => $desde->toDateString(), ...$datos]);
    }

    private function columnaDe(Vehiculo $unidad): string
    {
        return $unidad->tipo === TipoVehiculo::Tracto ? 'tracto_id' : 'carreta_id';
    }
}
