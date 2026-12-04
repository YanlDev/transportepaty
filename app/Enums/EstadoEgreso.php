<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * En qué va la plata de un pedido de compra o de un vale de gasto, leído
 * desde el pago y no desde el almacén: si espera a gerencia, si ya se
 * aprobó y falta pagar, o si ya salió.
 */
enum EstadoEgreso: string
{
    use HasLabel;

    case PorAprobar = 'por_aprobar';
    case PorPagar = 'por_pagar';
    case PagoParcial = 'pago_parcial';
    case Pagado = 'pagado';
    case Rechazado = 'rechazado';
    case Anulado = 'anulado';

    public function label(): string
    {
        return match ($this) {
            self::PorAprobar => 'Por aprobar',
            self::PorPagar => 'Por pagar',
            self::PagoParcial => 'Pago parcial',
            self::Pagado => 'Pagado',
            self::Rechazado => 'Rechazado',
            self::Anulado => 'Anulado',
        };
    }

    /**
     * El grupo en que cae al filtrar: un pago a medias sigue debiéndose, y lo
     * rechazado y lo anulado son lo mismo para quien busca qué se gastó.
     */
    public function grupo(): string
    {
        return match ($this) {
            self::PorAprobar => 'por_aprobar',
            self::PorPagar, self::PagoParcial => 'por_pagar',
            self::Pagado => 'pagado',
            self::Rechazado, self::Anulado => 'sin_efecto',
        };
    }

    /**
     * Si cuenta como plata pedida: lo rechazado y lo anulado no suman.
     */
    public function cuenta(): bool
    {
        return $this->grupo() !== 'sin_efecto';
    }
}
