import { Fragment } from 'react';
import type { ReactNode } from 'react';
import { EstadoVacio } from '@/components/ui/estado-vacio';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { cn } from '@/lib/utils';

export type Columna<T> = {
    clave: string;
    titulo?: ReactNode;
    /**
     * El ancho de la columna, como clase (`w-36`, `w-[18%]`). La que no lo
     * dice se reparte lo que sobra: ahí va el texto largo, que se corta.
     */
    ancho?: string;
    alinear?: 'derecha';
    /** Clases de la celda, además de las de la columna. */
    className?: string;
    /** Clases del encabezado y de la celda (una columna fija, por ejemplo). */
    claseColumna?: string;
    /** La celda tiene sus propios botones: tocarla no abre la fila. */
    conAcciones?: boolean;
    celda: (fila: T) => ReactNode;
};

type Props<T> = {
    filas: readonly T[];
    columnas: readonly (Columna<T> | false | null | undefined)[];
    clave: (fila: T) => string | number;
    /** Lo que se dice cuando no hay filas. */
    vacio?: ReactNode;
    /**
     * La fila en el celular. Con ella la tabla solo se ve en pantallas
     * anchas; sin ella la tabla se ve siempre y se desplaza a lo ancho.
     */
    tarjeta?: (fila: T) => ReactNode;
    onFila?: (fila: T) => void;
    claseFila?: (fila: T) => string | undefined;
    /**
     * Lo que una fila despliega debajo, a todo el ancho (un formulario
     * corto, por ejemplo); null si esa fila no despliega nada.
     */
    detalle?: (fila: T) => ReactNode;
    className?: string;
};

/**
 * Una lista de registros: tabla en pantallas anchas y, si se le da, una
 * tarjeta por registro en el celular. Las columnas tienen ancho fijo y lo
 * que no entra se corta con «…» en vez de empujar la tabla fuera de la
 * pantalla; cada pantalla solo dice qué columnas quiere.
 */
export function TablaDatos<T>({
    filas,
    columnas,
    clave,
    vacio = 'No hay nada que mostrar.',
    tarjeta,
    onFila,
    claseFila,
    detalle,
    className,
}: Props<T>) {
    const visibles = columnas.filter(
        (columna): columna is Columna<T> => Boolean(columna),
    );

    if (filas.length === 0) {
        return <EstadoVacio className={className}>{vacio}</EstadoVacio>;
    }

    return (
        <>
            {tarjeta && (
                <div className={cn('flex flex-col gap-2 md:hidden', className)}>
                    {filas.map((fila) => (
                        <div key={clave(fila)} className="contents">
                            {tarjeta(fila)}
                        </div>
                    ))}
                </div>
            )}

            <div
                className={cn(
                    'overflow-x-auto rounded-xl border bg-card',
                    tarjeta && 'max-md:hidden',
                    className,
                )}
            >
                <Table className="table-fixed">
                    <TableHeader>
                        <TableRow className="hover:bg-transparent">
                            {visibles.map((columna) => (
                                <TableHead
                                    key={columna.clave}
                                    className={cn(
                                        columna.ancho,
                                        columna.alinear === 'derecha' &&
                                            'text-right',
                                        columna.claseColumna,
                                    )}
                                >
                                    {columna.titulo}
                                </TableHead>
                            ))}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {filas.map((fila) => {
                            const desplegado = detalle?.(fila) ?? null;

                            return (
                            <Fragment key={clave(fila)}>
                            <TableRow
                                className={cn(
                                    onFila && 'cursor-pointer',
                                    desplegado !== null && 'border-b-0',
                                    claseFila?.(fila),
                                )}
                                onClick={onFila ? () => onFila(fila) : undefined}
                            >
                                {visibles.map((columna) => {
                                    const contenido = columna.celda(fila);

                                    return (
                                        <TableCell
                                            key={columna.clave}
                                            // El texto suelto que no entra
                                            // se corta y se lee completo al
                                            // pasar el mouse.
                                            title={
                                                typeof contenido === 'string'
                                                    ? contenido
                                                    : undefined
                                            }
                                            onClick={
                                                columna.conAcciones
                                                    ? (evento) =>
                                                          evento.stopPropagation()
                                                    : undefined
                                            }
                                            className={cn(
                                                'overflow-hidden text-ellipsis',
                                                columna.alinear === 'derecha' &&
                                                    'text-right',
                                                columna.claseColumna,
                                                columna.className,
                                            )}
                                        >
                                            {contenido}
                                        </TableCell>
                                    );
                                })}
                            </TableRow>
                            {desplegado !== null && (
                                <TableRow className="bg-muted/40 hover:bg-muted/40">
                                    <TableCell
                                        colSpan={visibles.length}
                                        className="p-4 whitespace-normal"
                                    >
                                        {desplegado}
                                    </TableCell>
                                </TableRow>
                            )}
                            </Fragment>
                            );
                        })}
                    </TableBody>
                </Table>
            </div>
        </>
    );
}

/** Un texto de una línea que se corta si no entra, con el completo al pasar el mouse. */
export function Truncado({
    children,
    className,
}: {
    children: string | null | undefined;
    className?: string;
}) {
    return (
        <span
            className={cn('block truncate', className)}
            title={children ?? undefined}
        >
            {children ?? '—'}
        </span>
    );
}
