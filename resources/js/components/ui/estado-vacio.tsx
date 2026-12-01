import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

type Props = {
    children: ReactNode;
    /** `sm` dentro de una tarjeta o una bandeja chica. */
    tamano?: 'md' | 'sm';
    className?: string;
};

/**
 * Lo que se dice cuando una lista no tiene nada que mostrar: una línea, sin
 * que parezca un error.
 */
export function EstadoVacio({ children, tamano = 'md', className }: Props) {
    return (
        <p
            className={cn(
                'rounded-xl border border-dashed text-center text-sm text-muted-foreground',
                tamano === 'md' ? 'p-6' : 'p-4',
                className,
            )}
        >
            {children}
        </p>
    );
}
