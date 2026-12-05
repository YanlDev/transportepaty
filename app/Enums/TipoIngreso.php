<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Por qué entra algo al almacén: se compró, volvió de una entrega sin
 * usarse, o lo devolvió una unidad que ya lo tenía (segunda mano).
 * El saldo inicial y los sobrantes entran por un conteo, no por un ingreso.
 */
enum TipoIngreso: string
{
    use HasLabel;

    case Compra = 'compra';
    case Devolucion = 'devolucion';
    case Reingreso = 'reingreso';

    public function label(): string
    {
        return match ($this) {
            self::Compra => 'Recepción de compra',
            self::Devolucion => 'Devolución',
            self::Reingreso => 'Reingreso de unidad',
        };
    }
}
