<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Dónde suele ir un ítem de equipamiento: las fajas, en la carreta; el
 * extintor y el botiquín, en el tracto. A la unidad completa (tracto con
 * carreta) se le exige todo, esté donde esté; esto decide qué se le exige a
 * un tracto sin carreta o a una carreta suelta, y dónde se propone cada cosa
 * al levantarla.
 */
enum AplicaEquipamiento: string
{
    use HasLabel;

    case Carreta = 'carreta';
    case Tracto = 'tracto';
    case Todas = 'todas';

    public function label(): string
    {
        return match ($this) {
            self::Carreta => 'Suele ir en la carreta',
            self::Tracto => 'Suele ir en el tracto',
            self::Todas => 'En cualquiera de los dos',
        };
    }

    public function incluye(TipoVehiculo $tipo): bool
    {
        return match ($this) {
            self::Todas => true,
            self::Carreta => $tipo === TipoVehiculo::Carreta,
            self::Tracto => $tipo === TipoVehiculo::Tracto,
        };
    }
}
