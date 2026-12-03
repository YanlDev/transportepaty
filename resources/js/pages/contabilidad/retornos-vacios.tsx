import { Head, Link, router, useForm } from '@inertiajs/react';
import { Undo2 } from 'lucide-react';
import { useState } from 'react';
import contabilidad from '@/actions/App/Http/Controllers/ContabilidadController';
import retornosVacios from '@/actions/App/Http/Controllers/RetornoVacioController';
import { show as verTicket } from '@/actions/App/Http/Controllers/VueltaController';
import { EmptyState } from '@/components/empty-state';
import { ListadoResponsivo } from '@/components/listado-responsivo';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialogo-responsivo';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Segmentado } from '@/components/ui/segmentado';
import { Spinner } from '@/components/ui/spinner';
import { TableCell, TableHead, TableRow } from '@/components/ui/table';
import {
    BORDE_RETORNO_VACIO,
    FONDO_RETORNO_VACIO,
} from '@/components/viajes/chip-retorno-vacio';
import { formatearFecha, formatearPlaca } from '@/lib/format';
import { cn } from '@/lib/utils';

type Retorno = {
    id: number;
    /** Cuándo se liberó la unidad vacía. */
    fecha: string;
    trayecto: string;
    placa: string;
    conductor: string | null;
    ticket: { id: number; codigo: string | null };
    nota: string | null;
    /** La GR que la unidad fue a cargar; null mientras no llega. */
    guia: {
        numero_gr: string;
        fecha: string;
        carga: string;
        cliente: string | null;
    } | null;
    factura: { numero: string; fecha_emision: string; pagada: boolean } | null;
};

type FacturaSugerida = {
    numero: string;
    fecha_emision: string;
    cliente: string | null;
    /** Cuántos retornos vacíos lleva ya. */
    retornos: number;
};

type Props = {
    retornos: Retorno[];
    facturas_sugeridas: FacturaSugerida[];
    puede_facturar: boolean;
};

type Situacion = 'por_facturar' | 'esperando' | 'facturado';
type Filtro = Situacion | 'todos';

function situacionDe(retorno: Retorno): Situacion {
    if (retorno.factura) {
        return 'facturado';
    }

    return retorno.guia ? 'por_facturar' : 'esperando';
}

/** Con una sola unidad, la factura que ya lleva retornos; si no, a elegir. */
function PonerEnFactura({
    seleccion,
    sugeridas,
    onCerrar,
    onListo,
}: {
    seleccion: Retorno[];
    sugeridas: FacturaSugerida[];
    onCerrar: () => void;
    onListo: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        retorno_ids: seleccion.map((retorno) => retorno.id),
        numero_factura: '',
    });
    const errores = errors as Record<string, string | undefined>;

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(retornosVacios.facturar().url, {
            preserveScroll: true,
            onSuccess: onListo,
        });
    };

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="md:max-w-md">
                <form onSubmit={enviar} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {seleccion.length === 1
                                ? 'Poner 1 retorno vacío en una factura'
                                : `Poner ${seleccion.length} retornos vacíos en una factura`}
                        </DialogTitle>
                        <DialogDescription>
                            Los retornos vacíos se facturan juntos, aparte del
                            flete. La factura ya tiene que estar subida en
                            Cobranza.
                        </DialogDescription>
                    </DialogHeader>
                    <ul className="flex max-h-40 flex-col gap-1 overflow-y-auto rounded-lg border p-2 text-sm">
                        {seleccion.map((retorno) => (
                            <li
                                key={retorno.id}
                                className="flex items-center justify-between gap-2"
                            >
                                <span className="font-mono text-xs">
                                    {formatearPlaca(retorno.placa)}
                                </span>
                                <span className="truncate text-xs text-muted-foreground">
                                    {retorno.trayecto} ·{' '}
                                    {formatearFecha(retorno.fecha)}
                                </span>
                            </li>
                        ))}
                    </ul>
                    <Field
                        label="Número de la factura"
                        error={
                            errores.numero_factura ??
                            errores.retorno_ids ??
                            errores.retornos
                        }
                        required
                    >
                        {(id) => (
                            <Input
                                id={id}
                                autoFocus
                                list="facturas-para-retornos"
                                placeholder="E001-1234"
                                maxLength={30}
                                value={data.numero_factura}
                                onChange={(evento) =>
                                    setData(
                                        'numero_factura',
                                        evento.target.value,
                                    )
                                }
                            />
                        )}
                    </Field>
                    <datalist id="facturas-para-retornos">
                        {sugeridas.map((factura) => (
                            <option key={factura.numero} value={factura.numero}>
                                {formatearFecha(factura.fecha_emision)}
                                {factura.cliente && ` · ${factura.cliente}`}
                                {factura.retornos > 0 &&
                                    ` · ya lleva ${factura.retornos}`}
                            </option>
                        ))}
                    </datalist>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button variant="outline" type="button">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            disabled={
                                processing || data.numero_factura.trim() === ''
                            }
                        >
                            {processing && <Spinner />}
                            Poner en la factura
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** De qué GR cuelga el cobro: la carga que la unidad fue a buscar. */
function Guia({ retorno }: { retorno: Retorno }) {
    if (!retorno.guia) {
        return (
            <span className="text-amber-700 dark:text-amber-500">
                Esperando su guía
            </span>
        );
    }

    return (
        <span className="flex flex-col">
            <span className="font-mono text-xs font-medium">
                {retorno.guia.numero_gr}
            </span>
            <span className="text-xs text-muted-foreground">
                {retorno.guia.carga} · {formatearFecha(retorno.guia.fecha)}
                {retorno.guia.cliente && ` · ${retorno.guia.cliente}`}
            </span>
        </span>
    );
}

function Factura({
    retorno,
    puedeFacturar,
}: {
    retorno: Retorno;
    puedeFacturar: boolean;
}) {
    if (!retorno.factura) {
        return retorno.guia ? (
            <span className="font-medium text-violet-800 dark:text-violet-300">
                Por facturar
            </span>
        ) : (
            <span className="text-muted-foreground">—</span>
        );
    }

    return (
        <span className="flex flex-col items-start">
            <span className="font-mono text-xs font-medium">
                {retorno.factura.numero}
            </span>
            <span className="text-xs text-muted-foreground">
                {formatearFecha(retorno.factura.fecha_emision)}
                {retorno.factura.pagada ? ' · pagada' : ' · por cobrar'}
            </span>
            {puedeFacturar && (
                <button
                    type="button"
                    className="text-xs text-muted-foreground underline underline-offset-2 hover:text-foreground"
                    onClick={() =>
                        router.delete(
                            retornosVacios.sacarDeLaFactura(retorno.id).url,
                            { preserveScroll: true },
                        )
                    }
                >
                    Sacar de la factura
                </button>
            )}
        </span>
    );
}

export default function RetornosVacios({
    retornos,
    facturas_sugeridas: sugeridas,
    puede_facturar: puedeFacturar,
}: Props) {
    const cuenta = (situacion: Situacion) =>
        retornos.filter((retorno) => situacionDe(retorno) === situacion).length;
    const porFacturar = cuenta('por_facturar');

    const [filtro, setFiltro] = useState<Filtro>(
        porFacturar > 0 ? 'por_facturar' : 'todos',
    );
    const [marcados, setMarcados] = useState<number[]>([]);
    const [facturando, setFacturando] = useState(false);

    const visibles = retornos.filter(
        (retorno) => filtro === 'todos' || situacionDe(retorno) === filtro,
    );
    const seleccion = retornos.filter(
        (retorno) =>
            marcados.includes(retorno.id) &&
            situacionDe(retorno) === 'por_facturar',
    );
    const marcables = visibles.filter(
        (retorno) => situacionDe(retorno) === 'por_facturar',
    );
    const todosMarcados =
        marcables.length > 0 &&
        marcables.every((retorno) => marcados.includes(retorno.id));

    const alternar = (id: number) =>
        setMarcados((actuales) =>
            actuales.includes(id)
                ? actuales.filter((otro) => otro !== id)
                : [...actuales, id],
        );

    const casilla = (retorno: Retorno) =>
        puedeFacturar &&
        situacionDe(retorno) === 'por_facturar' && (
            <Checkbox
                aria-label={`Seleccionar el retorno vacío de ${retorno.placa}`}
                checked={marcados.includes(retorno.id)}
                onCheckedChange={() => alternar(retorno.id)}
            />
        );

    return (
        <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
            <Head title="Retornos vacíos" />

            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 className="text-lg font-semibold">Retornos vacíos</h1>
                    <p className="text-sm text-muted-foreground">
                        Los regresos sin carga que se cobran. Cada uno cuelga de
                        la guía que la unidad fue a cargar, y se facturan todos
                        juntos, aparte del flete.
                    </p>
                </div>
                <Button asChild variant="outline">
                    <Link href={contabilidad.index()}>Ver cobranza</Link>
                </Button>
            </div>

            <div className="grid gap-3 sm:grid-cols-3">
                <div
                    className={cn(
                        'rounded-xl border p-4',
                        FONDO_RETORNO_VACIO,
                        BORDE_RETORNO_VACIO,
                    )}
                >
                    <p className="text-xs text-muted-foreground">
                        Por facturar
                    </p>
                    <p className="text-xl font-semibold text-violet-700 tabular-nums dark:text-violet-400">
                        {porFacturar}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        ya tienen su guía
                    </p>
                </div>
                <div className="rounded-xl border bg-card p-4">
                    <p className="text-xs text-muted-foreground">
                        Esperando su guía
                    </p>
                    <p className="text-xl font-semibold tabular-nums">
                        {cuenta('esperando')}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        la unidad todavía no vuelve a cargar
                    </p>
                </div>
                <div className="rounded-xl border bg-card p-4">
                    <p className="text-xs text-muted-foreground">Facturados</p>
                    <p className="text-xl font-semibold tabular-nums">
                        {cuenta('facturado')}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        ya están en una factura
                    </p>
                </div>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-3">
                <Segmentado
                    aria-label="Situación del retorno vacío"
                    valor={filtro}
                    onCambiar={setFiltro}
                    opciones={[
                        {
                            valor: 'por_facturar',
                            etiqueta: 'Por facturar',
                            cuenta: porFacturar,
                        },
                        {
                            valor: 'esperando',
                            etiqueta: 'Esperando guía',
                            cuenta: cuenta('esperando'),
                        },
                        {
                            valor: 'facturado',
                            etiqueta: 'Facturados',
                            cuenta: cuenta('facturado'),
                        },
                        {
                            valor: 'todos',
                            etiqueta: 'Todos',
                            cuenta: retornos.length,
                        },
                    ]}
                />
                {puedeFacturar && seleccion.length > 0 && (
                    <Button onClick={() => setFacturando(true)}>
                        Poner en factura · {seleccion.length}
                    </Button>
                )}
            </div>

            <ListadoResponsivo
                items={visibles}
                clave={(retorno) => retorno.id}
                vacio={
                    <EmptyState
                        expandir={false}
                        icono={<Undo2 className="size-7" />}
                        titulo={
                            retornos.length === 0
                                ? 'Todavía no hay retornos vacíos'
                                : 'Nada en esta situación'
                        }
                        descripcion={
                            retornos.length === 0
                                ? 'Se anotan en el ticket de la unidad, con «Regresa vacía».'
                                : 'Cambia el filtro para ver los demás.'
                        }
                    />
                }
                tarjeta={(retorno) => (
                    <div
                        className={cn(
                            'flex flex-col gap-2 rounded-xl border p-3 text-sm',
                            FONDO_RETORNO_VACIO,
                            BORDE_RETORNO_VACIO,
                        )}
                    >
                        <div className="flex items-center justify-between gap-2">
                            <span className="flex items-center gap-2">
                                {casilla(retorno)}
                                <span className="font-mono font-medium">
                                    {formatearPlaca(retorno.placa)}
                                </span>
                            </span>
                            <span className="text-xs tabular-nums">
                                Liberada el {formatearFecha(retorno.fecha)}
                            </span>
                        </div>
                        <p className="font-medium">{retorno.trayecto}</p>
                        {retorno.conductor && (
                            <p className="truncate text-xs text-muted-foreground">
                                {retorno.conductor}
                            </p>
                        )}
                        <Guia retorno={retorno} />
                        <div className="flex items-end justify-between gap-2 border-t border-violet-200 pt-2 dark:border-violet-900">
                            <Factura
                                retorno={retorno}
                                puedeFacturar={puedeFacturar}
                            />
                            <Link
                                href={verTicket(retorno.ticket.id)}
                                className="font-mono text-xs underline underline-offset-2"
                            >
                                {retorno.ticket.codigo ?? 'Ticket'}
                            </Link>
                        </div>
                    </div>
                )}
                encabezado={
                    <TableRow className="hover:bg-transparent">
                        {puedeFacturar && (
                            <TableHead className="w-0">
                                {marcables.length > 0 && (
                                    <Checkbox
                                        aria-label="Seleccionar todos los que faltan facturar"
                                        checked={todosMarcados}
                                        onCheckedChange={() =>
                                            setMarcados(
                                                todosMarcados
                                                    ? []
                                                    : marcables.map(
                                                          (retorno) =>
                                                              retorno.id,
                                                      ),
                                            )
                                        }
                                    />
                                )}
                            </TableHead>
                        )}
                        <TableHead>Liberada</TableHead>
                        <TableHead>Unidad</TableHead>
                        <TableHead>Trayecto vacío</TableHead>
                        <TableHead>Ticket</TableHead>
                        <TableHead>Se cobra con la GR</TableHead>
                        <TableHead>Factura</TableHead>
                    </TableRow>
                }
                fila={(retorno) => (
                    <TableRow className={FONDO_RETORNO_VACIO}>
                        {puedeFacturar && (
                            <TableCell>{casilla(retorno)}</TableCell>
                        )}
                        <TableCell className="whitespace-nowrap tabular-nums">
                            {formatearFecha(retorno.fecha)}
                        </TableCell>
                        <TableCell>
                            <span className="flex flex-col">
                                <span className="font-mono text-xs font-medium">
                                    {formatearPlaca(retorno.placa)}
                                </span>
                                {retorno.conductor && (
                                    <span className="max-w-44 truncate text-xs text-muted-foreground">
                                        {retorno.conductor}
                                    </span>
                                )}
                            </span>
                        </TableCell>
                        <TableCell>
                            <span className="flex flex-col">
                                <span className="font-medium whitespace-nowrap">
                                    {retorno.trayecto}
                                </span>
                                {retorno.nota && (
                                    <span className="max-w-56 truncate text-xs text-muted-foreground">
                                        {retorno.nota}
                                    </span>
                                )}
                            </span>
                        </TableCell>
                        <TableCell>
                            <Link
                                href={verTicket(retorno.ticket.id)}
                                className="font-mono text-xs underline underline-offset-2"
                            >
                                {retorno.ticket.codigo ?? 'Ver'}
                            </Link>
                        </TableCell>
                        <TableCell className="text-sm">
                            <Guia retorno={retorno} />
                        </TableCell>
                        <TableCell className="text-sm">
                            <Factura
                                retorno={retorno}
                                puedeFacturar={puedeFacturar}
                            />
                        </TableCell>
                    </TableRow>
                )}
            />

            {facturando && seleccion.length > 0 && (
                <PonerEnFactura
                    seleccion={seleccion}
                    sugeridas={sugeridas}
                    onCerrar={() => setFacturando(false)}
                    onListo={() => {
                        // Si ya no queda ninguno por facturar, se muestra
                        // dónde quedaron en vez de una lista vacía.
                        if (seleccion.length >= porFacturar) {
                            setFiltro('facturado');
                        }

                        setFacturando(false);
                        setMarcados([]);
                    }}
                />
            )}
        </div>
    );
}

RetornosVacios.layout = {
    breadcrumbs: [
        { title: 'Contabilidad', href: contabilidad.index().url },
        { title: 'Retornos vacíos', href: retornosVacios.index().url },
    ],
};
