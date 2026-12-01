import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

export type TonoAviso = 'atencion' | 'peligro' | 'info';

const TONOS: Record<TonoAviso, string> = {
    atencion:
        'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200',
    peligro:
        'border-red-300 bg-red-50 text-red-900 dark:border-red-900 dark:bg-red-950 dark:text-red-200',
    info: 'border-sky-300 bg-sky-50 text-sky-900 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-200',
};

type Props = ComponentProps<'div'> & { tono?: TonoAviso };

/**
 * Una nota corta dentro de la pantalla: algo que conviene saber antes de
 * seguir (ámbar), algo que lo impide (rojo) o un dato de contexto (azul).
 * Para lo que ya pasó se usa el toast; esto es para lo que sigue ahí.
 */
export function Aviso({ tono = 'atencion', className, ...props }: Props) {
    return (
        <div
            className={cn(
                'rounded-md border p-2 text-xs',
                TONOS[tono],
                className,
            )}
            {...props}
        />
    );
}
