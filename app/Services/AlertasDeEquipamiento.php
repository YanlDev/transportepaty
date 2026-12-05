<?php

namespace App\Services;

use App\Enums\TipoAlerta;
use App\Models\Acople;
use App\Models\ConteoEquipamiento;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\Vuelta;

/**
 * Los avisos del equipamiento de las unidades. Ninguno frena nada: el
 * ticket se programa y la unidad sale igual; solo se entera quien levanta
 * de que hay una entrega por hacer.
 *
 * Avisan únicamente de unidades que ya tienen un levantamiento: mientras no
 * se le haya entregado nada a nadie no hay entrega que reclamar.
 */
class AlertasDeEquipamiento
{
    public function __construct(
        private readonly Alertas $alertas,
        private readonly EquipamientoDeUnidades $equipamiento,
        private readonly AcoplesDeUnidades $acoples,
    ) {}

    /**
     * Con qué unidad iba el ticket antes de editarlo, para saber después
     * qué se le cambió.
     *
     * @return array{tracto_id: int, carreta_id: int|null, conductor_id: int|null}
     */
    public function unidadDe(Vuelta $vuelta): array
    {
        return [
            'tracto_id' => $vuelta->tracto_id,
            'carreta_id' => $vuelta->carreta_id,
            'conductor_id' => $vuelta->conductor_id,
        ];
    }

    /**
     * El ticket va con un conductor o una carreta que no son los que la
     * unidad tiene acoplados. Al editarlo solo avisa de lo que esa edición
     * cambió: corregir una parada no repite el aviso.
     *
     * @param  array{tracto_id: int, carreta_id: int|null, conductor_id: int|null}|null  $antes  lo que devolvió `unidadDe()` antes de editar
     */
    public function ticketProgramado(Vuelta $vuelta, ?User $autor, ?array $antes = null): void
    {
        $acople = Acople::query()
            ->vigentes()
            ->where('tracto_id', $vuelta->tracto_id)
            ->with(['carreta:id,placa', 'conductor:id,nombres,apellidos'])
            ->first();

        if ($acople === null || ! ConteoEquipamiento::query()->where('vehiculo_id', $vuelta->tracto_id)->exists()) {
            return;
        }

        $otraUnidad = $antes === null || $antes['tracto_id'] !== $vuelta->tracto_id;
        $otroConductor = $vuelta->conductor_id !== null
            && $vuelta->conductor_id !== $acople->conductor_id
            && ($otraUnidad || $antes['conductor_id'] !== $vuelta->conductor_id);
        $otraCarreta = $vuelta->carreta_id !== null
            && $vuelta->carreta_id !== $acople->carreta_id
            && ($otraUnidad || $antes['carreta_id'] !== $vuelta->carreta_id);

        if (! $otroConductor && ! $otraCarreta) {
            return;
        }

        $vuelta->loadMissing(['tracto:id,placa', 'carreta:id,placa', 'conductor:id,nombres,apellidos']);

        $this->alertas->avisar(
            TipoAlerta::TicketConOtraUnidad,
            "Ticket {$vuelta->codigo}: {$vuelta->tracto->placa} sale con ".match (true) {
                $otroConductor && $otraCarreta => 'otro conductor y otra carreta',
                $otroConductor => 'otro conductor',
                default => 'otra carreta',
            },
            implode("\n", [
                'En equipamiento la unidad figura con '.$this->conQuien($acople->conductor?->nombre_completo, $acople->carreta?->placa).'.',
                'El ticket va con '.$this->conQuien(
                    $otroConductor ? $vuelta->conductor?->nombre_completo : null,
                    $otraCarreta ? $vuelta->carreta?->placa : null,
                    completo: false,
                ).'.',
                'Si el cambio es de verdad, acóplala y entrega el equipamiento a quien la recibe.',
            ]),
            route('mantenimiento.equipamiento.show', $vuelta->tracto_id),
            $autor,
        );
    }

    /**
     * Lo que la unidad tenía pendiente antes de acoplarla de nuevo, para no
     * repetir el aviso si el cambio no deja nada nuevo por hacer.
     *
     * @return 'ambos'|'carreta'|'conductor'|null
     */
    public function pendienteDe(Vehiculo $tracto): ?string
    {
        return $this->equipamiento->pendiente(
            $this->equipamiento->paraVehiculo($tracto),
            $this->acoples->vigenteDe($tracto),
        );
    }

    /**
     * A una unidad ya levantada se le cambió el conductor o la carreta:
     * falta repasar el equipamiento con quien la recibe.
     *
     * @param  'ambos'|'carreta'|'conductor'|null  $antes  lo que devolvió `pendienteDe()` antes del cambio
     */
    public function unidadAcoplada(Vehiculo $tracto, ?string $antes, ?User $autor): void
    {
        $acople = $this->acoples->vigenteDe($tracto);
        $estado = $this->equipamiento->paraVehiculo($tracto);
        $pendiente = $this->equipamiento->pendiente($estado, $acople);

        if ($pendiente === null || $pendiente === $antes || $acople === null) {
            return;
        }

        $conductor = $acople->conductor?->nombre_completo;
        $carreta = $acople->carreta?->placa;
        $ultimo = ConteoEquipamiento::query()->with('conductor:id,nombres,apellidos')->find($estado['conteo']['id'] ?? null);

        $this->alertas->avisar(
            TipoAlerta::EntregaEquipamientoPendiente,
            match ($pendiente) {
                'conductor' => "{$tracto->placa}: falta entregar el equipamiento a {$conductor}",
                'carreta' => "{$tracto->placa}: falta revisar el equipamiento de la carreta {$carreta}",
                'ambos' => "{$tracto->placa} cambió de conductor y de carreta: falta el levantamiento",
            },
            implode("\n", array_filter([
                "Desde el {$acople->desde->format('d/m')} anda con ".$this->conQuien($conductor, $carreta).'.',
                $ultimo === null ? null : "El último levantamiento es del {$ultimo->fecha->format('d/m')}".($ultimo->conductor ? ", con {$ultimo->conductor->nombre_completo}" : '').'.',
            ])),
            route('mantenimiento.equipamiento.levantamiento', $tracto),
            $autor,
        );
    }

    /**
     * «Juan Pérez y la carreta BEK-993», o lo que haya de los dos.
     */
    private function conQuien(?string $conductor, ?string $carreta, bool $completo = true): string
    {
        return implode(' y ', array_filter([
            $conductor ?? ($completo ? 'sin conductor' : null),
            $carreta === null ? ($completo ? 'sin carreta' : null) : "la carreta {$carreta}",
        ]));
    }
}
