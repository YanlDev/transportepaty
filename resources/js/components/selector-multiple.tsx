import { Check, ChevronDownIcon, X } from 'lucide-react';
import { useState } from 'react';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { cn } from '@/lib/utils';

export type OpcionMultiple = {
    valor: number;
    etiqueta: string;
    /** Texto extra que también matchea al escribir. */
    detalle?: string;
};

/**
 * Elegir varios valores de una lista larga escribiendo: varias placas, varios
 * conductores. Es el hermano de `SelectorBuscable`, que elige uno solo; acá
 * el panel no se cierra al marcar, y lo elegido queda a la vista debajo como
 * etiquetas que se quitan con un toque.
 */
export function SelectorMultiple({
    id,
    valores,
    onCambio,
    etiqueta,
    opciones,
    invalido,
}: {
    id?: string;
    valores: number[];
    onCambio: (valores: number[]) => void;
    /** Lo que se lee con nada elegido, p. ej. «Elige las placas». */
    etiqueta: string;
    opciones: OpcionMultiple[];
    invalido?: boolean;
}) {
    const [abierto, setAbierto] = useState(false);
    const elegidas = opciones.filter((opcion) =>
        valores.includes(opcion.valor),
    );

    const alternar = (valor: number) =>
        onCambio(
            valores.includes(valor)
                ? valores.filter((otro) => otro !== valor)
                : [...valores, valor],
        );

    return (
        <div className="flex flex-col gap-1.5">
            <Popover open={abierto} onOpenChange={setAbierto}>
                <PopoverTrigger asChild>
                    <button
                        id={id}
                        type="button"
                        role="combobox"
                        aria-expanded={abierto}
                        aria-label={etiqueta}
                        aria-invalid={invalido}
                        className="flex h-9 w-full items-center justify-between gap-2 rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs transition-[color,box-shadow] outline-none hover:bg-accent/40 focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive aria-invalid:ring-destructive/20"
                    >
                        <span
                            className={cn(
                                'min-w-0 truncate',
                                elegidas.length === 0 &&
                                    'text-muted-foreground',
                            )}
                        >
                            {elegidas.length === 0
                                ? etiqueta
                                : elegidas.length === 1
                                  ? '1 elegido'
                                  : `${elegidas.length} elegidos`}
                        </span>
                        <ChevronDownIcon className="size-4 shrink-0 opacity-50" />
                    </button>
                </PopoverTrigger>

                <PopoverContent className="w-(--radix-popover-trigger-width) max-w-[calc(100vw-2rem)] min-w-[min(20rem,calc(100vw-2rem))] p-0">
                    <Command>
                        <CommandInput placeholder="Buscar..." />
                        <CommandList>
                            <CommandEmpty>Sin coincidencias.</CommandEmpty>
                            <CommandGroup>
                                {opciones.map((opcion) => (
                                    <CommandItem
                                        key={opcion.valor}
                                        value={`${opcion.etiqueta} ${opcion.detalle ?? ''}`}
                                        onSelect={() => alternar(opcion.valor)}
                                    >
                                        <Check
                                            className={cn(
                                                'text-primary',
                                                !valores.includes(
                                                    opcion.valor,
                                                ) && 'opacity-0',
                                            )}
                                        />
                                        <span className="min-w-0 flex-1 truncate">
                                            {opcion.etiqueta}
                                        </span>
                                        {opcion.detalle && (
                                            <span className="shrink-0 text-xs text-muted-foreground">
                                                {opcion.detalle}
                                            </span>
                                        )}
                                    </CommandItem>
                                ))}
                            </CommandGroup>
                        </CommandList>
                    </Command>
                </PopoverContent>
            </Popover>

            {elegidas.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                    {elegidas.map((opcion) => (
                        <span
                            key={opcion.valor}
                            className="inline-flex items-center gap-1 rounded-md bg-muted py-0.5 pr-1 pl-2 text-xs font-medium"
                        >
                            {opcion.etiqueta}
                            <button
                                type="button"
                                onClick={() => alternar(opcion.valor)}
                                aria-label={`Quitar ${opcion.etiqueta}`}
                                className="rounded p-0.5 text-muted-foreground hover:bg-background hover:text-foreground"
                            >
                                <X className="size-3" />
                            </button>
                        </span>
                    ))}
                </div>
            )}
        </div>
    );
}
