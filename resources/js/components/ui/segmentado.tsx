import { cn } from '@/lib/utils';

export type OpcionSegmentado<T extends string> = {
    valor: T;
    etiqueta: string;
    /** El número que acompaña a la etiqueta: «En ida · 25». */
    cuenta?: number;
    /** Clase de color del punto que va antes de la etiqueta. */
    punto?: string;
};

type Props<T extends string> = {
    opciones: readonly OpcionSegmentado<T>[];
    valor: T | null;
    onCambiar: (valor: T) => void;
    /**
     * `primario` para lo que parte la pantalla (las pestañas); `suave` para
     * un ajuste menor, como cambiar de lista a calendario.
     */
    variante?: 'primario' | 'suave';
    className?: string;
    'aria-label'?: string;
};

/**
 * Varias opciones de las que se elige una, en una sola pieza: las pestañas
 * de una bandeja o un cambio de vista. Si no entra a lo ancho se desliza, sin
 * montarse sobre lo que tenga al lado.
 */
export function Segmentado<T extends string>({
    opciones,
    valor,
    onCambiar,
    variante = 'primario',
    className,
    'aria-label': etiqueta,
}: Props<T>) {
    return (
        <div className={cn('max-w-full overflow-x-auto', className)}>
            <div
                role="group"
                aria-label={etiqueta}
                className="inline-flex rounded-lg border p-0.5"
            >
                {opciones.map((opcion) => {
                    const activa = valor === opcion.valor;

                    return (
                        <button
                            key={opcion.valor}
                            type="button"
                            onClick={() => onCambiar(opcion.valor)}
                            aria-pressed={activa}
                            className={cn(
                                'flex min-h-9 items-center gap-1.5 rounded-md px-3 py-1.5 text-sm whitespace-nowrap transition pointer-coarse:min-h-11',
                                variante === 'primario' && 'font-medium',
                                activa
                                    ? variante === 'primario'
                                        ? 'bg-primary text-primary-foreground'
                                        : 'bg-muted font-medium text-foreground'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {opcion.punto && (
                                <span
                                    className={cn(
                                        'size-2 rounded-full',
                                        opcion.punto,
                                    )}
                                />
                            )}
                            {opcion.etiqueta}
                            {opcion.cuenta !== undefined &&
                                ` · ${opcion.cuenta}`}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}
