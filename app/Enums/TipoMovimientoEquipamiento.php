<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Lo que cambia el equipamiento de una unidad sin que el almacén se lo
 * entregue: lo que ya tenía en su primer conteo, lo que se le pasa a otra
 * unidad, lo que se da de baja y lo que devuelve al almacén porque todavía
 * sirve. Lo que sale del almacén se lee de las entregas.
 */
enum TipoMovimientoEquipamiento: string
{
    use HasLabel;

    case SaldoInicial = 'saldo_inicial';
    case Traslado = 'traslado';
    case Baja = 'baja';
    case Reingreso = 'reingreso';

    public function label(): string
    {
        return match ($this) {
            self::SaldoInicial => 'Saldo inicial',
            self::Traslado => 'Traslado a otra unidad',
            self::Baja => 'Baja',
            self::Reingreso => 'Devuelto al almacén',
        };
    }
}
