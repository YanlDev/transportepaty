import { StatusBadge } from '@/components/ui/status-badge';
import type { Egreso } from '@/types/egresos';
import { TONO_EGRESO } from '@/types/egresos';

/**
 * En qué va la plata de un pedido o de un vale. Lo que ya pasó su fecha de
 * pago se dice vencido, que es lo que hay que mirar primero.
 */
export function EstadoEgresoBadge({ egreso }: { egreso: Egreso }) {
    return egreso.vencido ? (
        <StatusBadge label="Vencido" tone="danger" dot={false} />
    ) : (
        <StatusBadge
            label={egreso.estado_label}
            tone={TONO_EGRESO[egreso.estado]}
            dot={false}
        />
    );
}
