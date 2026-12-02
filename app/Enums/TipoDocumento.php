<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

enum TipoDocumento: string
{
    use HasLabel;

    case TarjetaPropiedad = 'tarjeta_propiedad';
    case Soat = 'soat';
    case RevisionTecnicaCarga = 'revision_tecnica_carga';
    case HabilitacionMtc = 'habilitacion_mtc';
    case Matpel = 'matpel';
    case Bonificacion = 'bonificacion';
    case PaseVehicular = 'pase_vehicular';
    case Otro = 'otro';

    public function label(): string
    {
        return match ($this) {
            self::TarjetaPropiedad => 'Tarjeta de propiedad',
            self::Soat => 'SOAT',
            self::RevisionTecnicaCarga => 'Revisión técnica de mercancías',
            self::HabilitacionMtc => 'TUC (habilitación MTC)',
            self::Matpel => 'MATPEL (materiales peligrosos)',
            self::Bonificacion => 'Permiso de bonificación (PROVIAS)',
            self::PaseVehicular => 'Pase vehicular (San Rafael)',
            self::Otro => 'Otro',
        };
    }

    /**
     * Etiqueta corta para listados densos, donde el nombre completo no entra.
     * El nombre largo va siempre en el tooltip.
     */
    public function abreviatura(): string
    {
        return match ($this) {
            self::TarjetaPropiedad => 'T. PROP',
            self::Soat => 'SOAT',
            self::RevisionTecnicaCarga => 'REV. TÉC',
            self::HabilitacionMtc => 'TUC',
            self::Matpel => 'MATPEL',
            self::Bonificacion => 'BONIF',
            self::PaseVehicular => 'PASE',
            self::Otro => 'OTRO',
        };
    }

    /**
     * Indica si el documento aplica al tipo de vehículo indicado. Las carretas
     * exigen los mismos documentos que el tracto salvo el SOAT, que solo
     * corresponde a la unidad motriz.
     */
    public function aplicaA(TipoVehiculo $tipo): bool
    {
        if ($this === self::Soat) {
            return $tipo === TipoVehiculo::Tracto;
        }

        return true;
    }

    /**
     * Indica si el documento es exigible para que la unidad salga a ruta. No lo
     * son «Otro», que es un cajón para papeles sueltos, ni el pase vehicular de
     * la mina, que solo lo llevan las unidades que entran a San Rafael: a una
     * que no sube no se le puede marcar como faltante. Lo que no es exigible no
     * entra en el semáforo documental, aunque su vencimiento sí se avisa.
     */
    public function esObligatorio(): bool
    {
        return ! in_array($this, [self::PaseVehicular, self::Otro], true);
    }

    /**
     * Indica si este tipo de documento suele tener fecha de vencimiento.
     * Solo es una sugerencia para la UI; el vencimiento siempre es opcional.
     */
    public function sueleVencer(): bool
    {
        return match ($this) {
            self::Soat, self::RevisionTecnicaCarga, self::HabilitacionMtc, self::Matpel, self::PaseVehicular => true,
            self::TarjetaPropiedad, self::Bonificacion, self::Otro => false,
        };
    }
}
