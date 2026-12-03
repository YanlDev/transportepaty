import { Undo2 } from 'lucide-react';
import { cn } from '@/lib/utils';

/**
 * El fondo morado de todo lo que tiene que ver con un retorno vacío que se
 * cobra: la GR de la que cuelga, su parada en el ticket, su fila en la lista
 * de facturación. Un solo color para reconocerlos de lejos.
 */
export const FONDO_RETORNO_VACIO =
    'bg-violet-50 hover:bg-violet-100/70 dark:bg-violet-950/30 dark:hover:bg-violet-950/50';

export const BORDE_RETORNO_VACIO = 'border-violet-300 dark:border-violet-800';

/** La etiqueta «Retorno vacío», con el trayecto si se le pasa. */
export function ChipRetornoVacio({
    trayecto,
    className,
}: {
    trayecto?: string;
    className?: string;
}) {
    return (
        <span
            title={
                trayecto
                    ? `Retorno vacío que se cobra: ${trayecto}`
                    : 'Retorno vacío que se cobra'
            }
            className={cn(
                'inline-flex items-center gap-1 rounded-full bg-violet-600 px-2 py-0.5 text-[11px] font-medium whitespace-nowrap text-white dark:bg-violet-500',
                className,
            )}
        >
            <Undo2 className="size-3" />
            Retorno vacío
        </span>
    );
}
