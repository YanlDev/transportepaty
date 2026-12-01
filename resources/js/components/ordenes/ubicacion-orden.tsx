import { MapPin } from 'lucide-react';
import { cn } from '@/lib/utils';

/**
 * Dónde está la unidad de una orden que no se trabaja en la base: se ve
 * junto al estado, para que nadie la busque en el patio de Juliaca.
 */
export function UbicacionOrden({
    ubicacion,
    className,
}: {
    ubicacion: string | null;
    className?: string;
}) {
    if (!ubicacion) {
        return null;
    }

    return (
        <span
            className={cn(
                'inline-flex max-w-full items-center gap-1 rounded-full bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-800 ring-1 ring-sky-600/20 dark:bg-sky-950 dark:text-sky-200',
                className,
            )}
            title={`Fuera de la base: ${ubicacion}`}
        >
            <MapPin className="size-3 shrink-0" />
            <span className="truncate">{ubicacion}</span>
        </span>
    );
}
