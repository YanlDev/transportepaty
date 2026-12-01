import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

type Props = Omit<ComponentProps<'button'>, 'type' | 'aria-pressed'> & {
    activo: boolean;
    /** `sm` para los atajos que van pegados a otro filtro. */
    tamano?: 'md' | 'sm';
};

/**
 * Un filtro que se prende y se apaga: «Mina · 116», «Solo pendientes»,
 * «Hoy». Se combina con los demás; no reemplaza a las pestañas.
 */
export function ChipFiltro({
    activo,
    tamano = 'md',
    className,
    ...props
}: Props) {
    return (
        <button
            type="button"
            aria-pressed={activo}
            className={cn(
                'rounded-full border whitespace-nowrap transition',
                tamano === 'md'
                    ? 'min-h-9 px-3 text-sm pointer-coarse:min-h-11'
                    : 'min-h-8 px-2.5 text-xs pointer-coarse:min-h-10',
                activo
                    ? 'border-primary bg-accent font-medium text-accent-foreground'
                    : 'text-muted-foreground hover:text-foreground',
                className,
            )}
            {...props}
        />
    );
}
