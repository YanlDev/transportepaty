<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Cómo está una pieza con código mientras no la tiene ninguna unidad: lista
 * para entregar, esperando que la manden a recargar, o donde el proveedor.
 */
enum EstadoPiezaEnAlmacen: string
{
    use HasLabel;

    case Lista = 'lista';
    case PorRecargar = 'por_recargar';
    case EnRecarga = 'en_recarga';

    public function label(): string
    {
        return match ($this) {
            self::Lista => 'Lista para entregar',
            self::PorRecargar => 'Por recargar',
            self::EnRecarga => 'En recarga',
        };
    }
}
