import { Head, Link, router, setLayoutProps, useForm } from '@inertiajs/react';
import {
    ArrowLeftRight,
    CalendarClock,
    ClipboardList,
    FileDown,
    PackagePlus,
    RefreshCw,
    Tag,
    Undo2,
    Trash2,
    XCircle,
} from 'lucide-react';
import { useRef, useState } from 'react';
import {
    acta,
    firmada,
    reporte,
} from '@/actions/App/Http/Controllers/ActaEquipamientoController';
import equipamiento, {
    anularMovimiento,
    darDeBaja,
    reingresar,
    trasladar,
    vencimiento,
} from '@/actions/App/Http/Controllers/EquipamientoCarretaController';
import mantenimiento from '@/actions/App/Http/Controllers/MantenimientoController';
import piezas from '@/actions/App/Http/Controllers/PiezaEquipamientoController';
import reposicionesRutas from '@/actions/App/Http/Controllers/ReposicionEquipamientoController';
import { AnularDialog } from '@/components/almacen/anular-dialog';
import { ConfirmarBorradoDialog } from '@/components/confirmar-borrado-dialog';
import { AcopleDeUnidadCard } from '@/components/equipamiento/acople-de-unidad';
import {
    CambiarPiezaDialog,
    RecargaDePiezaDialog,
} from '@/components/equipamiento/cambio-de-extintor';
import { EstadoEquipamientoBadge } from '@/components/equipamiento/estado-equipamiento';
import InputError from '@/components/input-error';
import { SelectorBuscable } from '@/components/selector-buscable';
import { Aviso } from '@/components/ui/aviso';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialogo-responsivo';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { usePermisos } from '@/hooks/use-permisos';
import { formatearFecha, formatearPlaca } from '@/lib/format';
import { cn } from '@/lib/utils';
import type {
    AcopleDeUnidad,
    ConteoEquipamiento,
    EquipamientoCarreta,
    FotoEquipamiento,
    ItemCarreta,
    MovimientoEquipamiento,
    OpcionesDeAcople,
    PendienteDeUnidad,
    PiezaEnAlmacen,
    PiezaEquipamiento,
} from '@/types/equipamiento';

type Props = {
    carreta: EquipamientoCarreta;
    /** Con qué carreta y qué conductor anda hoy; null si no está acoplada. */
    acople: AcopleDeUnidad | null;
    historialAcoples: AcopleDeUnidad[];
    /** Lo que se puede elegir al acoplar; null si desde acá no se acopla. */
    acoplar: OpcionesDeAcople | null;
    /** Cambió el conductor o la carreta y nadie repasó la unidad. */
    pendiente: PendienteDeUnidad;
    /** Las fotos más recientes de cada ítem, por su id. */
    fotos: Record<number, FotoEquipamiento[]>;
    /** Lo pedido al almacén que todavía no llegó, por id de ítem. */
    reposiciones: Record<
        number,
        {
            id: number;
            pendiente: number;
            hay: number;
            en_compra: string | null;
        }
    >;
    /** Las piezas con código que están en el almacén, por id de ítem. */
    piezasEnAlmacen: Record<number, PiezaEnAlmacen[]>;
    conteos: ConteoEquipamiento[];
    movimientos: MovimientoEquipamiento[];
    /** Las demás unidades, para los traslados. */
    unidades: { id: number; placa: string; tipo: string }[];
    puedeAnular: boolean;
    hoy: string;
};

type Accion = {
    tipo:
        | 'traslado'
        | 'baja'
        | 'reingreso'
        | 'vencimiento'
        | 'reposicion'
        | 'cambio'
        | 'recarga';
    item: ItemCarreta;
};

/**
 * La ficha de equipamiento de una unidad: lo que tiene frente a lo que debe
 * llevar, con sus fotos y vencimientos, y de dónde salió cada cosa. Lo nuevo
 * llega del almacén con un vale a nombre de la unidad; acá se hace el
 * levantamiento, se pasa a otra unidad, se devuelve al almacén lo que
 * todavía sirve y se da de baja lo que no.
 */
export default function EquipamientoCarretaShow({
    carreta,
    acople,
    historialAcoples,
    acoplar,
    pendiente,
    fotos,
    reposiciones,
    piezasEnAlmacen,
    conteos,
    movimientos,
    unidades,
    puedeAnular,
    hoy,
}: Props) {
    const { puede } = usePermisos();
    const puedeContar = puede('mantenimiento.equipamiento');
    const [accion, setAccion] = useState<Accion | null>(null);
    const [pieza, setPieza] = useState<PiezaEquipamiento | null>(null);
    const placa = formatearPlaca(carreta.placa);

    setLayoutProps({
        breadcrumbs: [
            { title: 'Mantenimiento', href: mantenimiento.index().url },
            { title: 'Equipamiento', href: equipamiento.index().url },
            { title: placa, href: equipamiento.show(carreta.id).url },
        ],
    });

    return (
        <div className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-6 p-4 md:p-6">
            <Head title={`Equipamiento ${placa}`} />

            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex flex-col gap-1">
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-semibold tracking-wide">
                            {placa}
                        </h1>
                        <EstadoEquipamientoBadge
                            estado={carreta.estado}
                            label={carreta.estado_label}
                        />
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {carreta.tipo === 'carreta' ? 'Carreta' : 'Tracto'}
                        {carreta.marca && ` · ${carreta.marca}`} ·{' '}
                        {carreta.conteo_fecha
                            ? `levantamiento del ${formatearFecha(carreta.conteo_fecha)}`
                            : 'sin levantamiento'}
                    </p>
                </div>
                <div className="flex gap-2">
                    <Button variant="outline" asChild>
                        {/* Descarga: no es una visita de Inertia. */}
                        <a href={reporte(carreta.id).url}>
                            <FileDown className="size-4" />
                            Reporte
                        </a>
                    </Button>
                    {puedeContar && (
                        <Button asChild className="flex-1">
                            <Link href={equipamiento.levantamiento(carreta.id)}>
                                <ClipboardList className="size-4" />
                                {carreta.conteo_fecha
                                    ? 'Revisar de nuevo'
                                    : 'Hacer levantamiento'}
                            </Link>
                        </Button>
                    )}
                </div>
            </div>

            <AcopleDeUnidadCard
                key={acople?.id ?? 'suelta'}
                unidad={carreta}
                acople={acople}
                historial={historialAcoples}
                opciones={acoplar}
                hoy={hoy}
            />

            {pendiente && (
                <Aviso className="flex flex-col gap-2 text-sm sm:flex-row sm:items-center sm:justify-between">
                    <span>
                        {pendiente === 'carreta'
                            ? `Cambió la carreta y falta revisar lo que trae${acople?.carreta ? ` ${formatearPlaca(acople.carreta.placa)}` : ''}.`
                            : pendiente === 'conductor'
                              ? `Entrega pendiente: ${acople?.conductor?.nombre ?? 'el conductor nuevo'} todavía no recibió el equipamiento.`
                              : `Cambiaron el conductor y la carreta: falta la entrega a ${acople?.conductor?.nombre ?? 'el conductor nuevo'}.`}
                    </span>
                    {puedeContar && (
                        <Button size="sm" variant="outline" asChild>
                            <Link href={equipamiento.levantamiento(carreta.id)}>
                                {pendiente === 'carreta'
                                    ? 'Revisar la carreta'
                                    : 'Hacer la entrega'}
                            </Link>
                        </Button>
                    )}
                </Aviso>
            )}

            <p className="text-xs text-muted-foreground">
                Lo que la unidad tiene sale de su levantamiento y de los vales
                de almacén a su nombre. Si falta algo, se pide al almacén: no se
                agrega acá.
            </p>

            <ul className="flex flex-col divide-y rounded-xl border bg-card">
                {carreta.items.map((item) => (
                    <li
                        key={item.id}
                        className="flex flex-col gap-2 px-4 py-3 text-sm"
                    >
                        <div className="flex items-start justify-between gap-3">
                            <div className="min-w-0">
                                <span className="font-medium">
                                    {item.nombre}
                                </span>
                                <span className="block text-xs text-muted-foreground">
                                    {item.minimo !== null
                                        ? `Debe llevar ${item.minimo}`
                                        : 'Sin cantidad fija'}
                                    {carreta.tipo === 'tracto' &&
                                        item.en_carreta > 0 &&
                                        ` · ${item.en_carreta === item.asignado ? 'va' : `${item.en_carreta} van`} en la carreta`}
                                    {(item.danadas ?? 0) > 0 && (
                                        <span className="text-amber-700 dark:text-amber-400">
                                            {' '}
                                            · {item.danadas} dañadas: dalas de
                                            baja
                                        </span>
                                    )}
                                    {item.sin_explicar > 0 && (
                                        <span className="text-red-700 dark:text-red-400">
                                            {' '}
                                            · el último conteo no encontró{' '}
                                            {item.sin_explicar}
                                        </span>
                                    )}
                                </span>
                                {item.lleva_vencimiento && !item.por_pieza && (
                                    <span
                                        className={cn(
                                            'block text-xs',
                                            item.vencido
                                                ? 'font-medium text-red-700 dark:text-red-400'
                                                : item.por_vencer
                                                  ? 'text-amber-700 dark:text-amber-400'
                                                  : 'text-muted-foreground',
                                        )}
                                    >
                                        {item.vence_el
                                            ? `${item.vencido ? 'Venció' : 'Vence'} el ${formatearFecha(item.vence_el)}`
                                            : 'Sin fecha de vencimiento anotada'}
                                    </span>
                                )}
                            </div>
                            <div className="shrink-0 text-right">
                                <span className="text-lg font-semibold tabular-nums">
                                    {item.asignado}
                                </span>
                                {item.faltan > 0 && (
                                    <span className="block text-xs font-medium text-red-700 dark:text-red-400">
                                        faltan {item.faltan}
                                    </span>
                                )}
                            </div>
                        </div>
                        <Fotos fotos={fotos[item.id] ?? []} de={item.nombre} />
                        {item.por_pieza &&
                            (item.piezas.length > 0 || item.sin_codigo > 0) && (
                                <div className="flex flex-wrap items-center gap-1.5">
                                    {item.piezas.map((una) => (
                                        <button
                                            key={una.id}
                                            type="button"
                                            disabled={!puedeContar}
                                            onClick={() => setPieza(una)}
                                            className={cn(
                                                'flex flex-col rounded-lg border px-2.5 py-1.5 text-left text-xs transition-colors enabled:hover:bg-accent/50',
                                                una.vencido &&
                                                    'border-red-300 dark:border-red-800',
                                                una.por_vencer &&
                                                    'border-amber-300 dark:border-amber-800',
                                            )}
                                            aria-label={`Datos de ${una.codigo}`}
                                        >
                                            <span className="font-mono text-sm font-semibold text-primary">
                                                {una.codigo}
                                                {carreta.tipo === 'tracto' &&
                                                    una.en_carreta && (
                                                        <span className="ml-1.5 font-sans text-xs font-normal text-muted-foreground">
                                                            en la carreta
                                                        </span>
                                                    )}
                                            </span>
                                            <span className="text-muted-foreground">
                                                {[
                                                    una.descripcion,
                                                    una.serie &&
                                                        `serie ${una.serie}`,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ') ||
                                                    (puedeContar
                                                        ? 'Anota qué es'
                                                        : 'Sin datos')}
                                            </span>
                                            {item.lleva_vencimiento && (
                                                <span
                                                    className={cn(
                                                        una.vencido
                                                            ? 'font-medium text-red-700 dark:text-red-400'
                                                            : una.por_vencer
                                                              ? 'text-amber-700 dark:text-amber-400'
                                                              : 'text-muted-foreground',
                                                    )}
                                                >
                                                    {una.vence_el
                                                        ? `${una.vencido ? 'Venció' : 'Vence'} el ${formatearFecha(una.vence_el)}`
                                                        : 'Sin vencimiento anotado'}
                                                </span>
                                            )}
                                        </button>
                                    ))}
                                    {puedeContar && item.sin_codigo > 0 && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                router.post(
                                                    piezas.store(carreta.id)
                                                        .url,
                                                    {
                                                        item_equipamiento_id:
                                                            item.id,
                                                    },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <Tag className="size-3.5" />
                                            Poner código
                                            {item.sin_codigo > 1 &&
                                                ` (${item.sin_codigo})`}
                                        </Button>
                                    )}
                                    {/* Si lo que llegó es una pieza que otra
                                        unidad devolvió, ya tiene su código. */}
                                    {puedeContar &&
                                        item.sin_codigo > 0 &&
                                        (piezasEnAlmacen[item.id] ?? []).map(
                                            (una) => (
                                                <Button
                                                    key={una.id}
                                                    variant="outline"
                                                    size="sm"
                                                    title={
                                                        una.vino_de
                                                            ? `Volvió al almacén desde ${formatearPlaca(una.vino_de)}`
                                                            : 'Está en el almacén'
                                                    }
                                                    onClick={() =>
                                                        router.post(
                                                            piezas.store(
                                                                carreta.id,
                                                            ).url,
                                                            {
                                                                item_equipamiento_id:
                                                                    item.id,
                                                                pieza_equipamiento_id:
                                                                    una.id,
                                                            },
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    <Undo2 className="size-3.5" />
                                                    Es la {una.codigo}
                                                </Button>
                                            ),
                                        )}
                                </div>
                            )}
                        {reposiciones[item.id] ? (
                            <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-sky-500/40 bg-sky-500/5 px-3 py-2 text-xs">
                                <span>
                                    <span className="font-medium">
                                        Reposición pedida al almacén:{' '}
                                        {reposiciones[item.id].pendiente}
                                    </span>
                                    <span className="block text-muted-foreground">
                                        {reposiciones[item.id].hay >=
                                        reposiciones[item.id].pendiente
                                            ? 'Hay en el almacén: falta que la entreguen'
                                            : reposiciones[item.id].en_compra
                                              ? `En compra · ${reposiciones[item.id].en_compra}`
                                              : 'No hay en el almacén: hay que comprarla'}
                                    </span>
                                </span>
                                {puedeContar && (
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() =>
                                            router.delete(
                                                reposicionesRutas.destroy(
                                                    reposiciones[item.id].id,
                                                ).url,
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Retirar pedido
                                    </Button>
                                )}
                            </div>
                        ) : (
                            puedeContar &&
                            (item.faltan > 0 || item.minimo === null) && (
                                <Button
                                    variant={
                                        item.faltan > 0 ? 'default' : 'outline'
                                    }
                                    size="sm"
                                    className="self-start"
                                    onClick={() =>
                                        setAccion({ tipo: 'reposicion', item })
                                    }
                                >
                                    <PackagePlus className="size-3.5" />
                                    Pedir reposición
                                </Button>
                            )
                        )}
                        {puedeContar &&
                            (item.asignado > 0 ||
                                (item.lleva_vencimiento &&
                                    !item.por_pieza)) && (
                                <div className="flex flex-wrap gap-1.5">
                                    {/* El extintor no se bota al vencer: se
                                        cambia por uno recargado. */}
                                    {item.se_recarga &&
                                        item.piezas.length > 0 && (
                                            <>
                                                <Button
                                                    size="sm"
                                                    variant={
                                                        item.vencido ||
                                                        item.por_vencer
                                                            ? 'default'
                                                            : 'outline'
                                                    }
                                                    onClick={() =>
                                                        setAccion({
                                                            tipo: 'cambio',
                                                            item,
                                                        })
                                                    }
                                                >
                                                    <RefreshCw className="size-3.5" />
                                                    Cambiar por otro
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() =>
                                                        setAccion({
                                                            tipo: 'recarga',
                                                            item,
                                                        })
                                                    }
                                                >
                                                    <CalendarClock className="size-3.5" />
                                                    Anotar recarga
                                                </Button>
                                            </>
                                        )}
                                    {item.asignado > 0 && (
                                        <>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setAccion({
                                                        tipo: 'traslado',
                                                        item,
                                                    })
                                                }
                                            >
                                                <ArrowLeftRight className="size-3.5" />
                                                Pasar a otra unidad
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setAccion({
                                                        tipo: 'reingreso',
                                                        item,
                                                    })
                                                }
                                            >
                                                <Undo2 className="size-3.5" />
                                                Devolver al almacén
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setAccion({
                                                        tipo: 'baja',
                                                        item,
                                                    })
                                                }
                                            >
                                                <XCircle className="size-3.5" />
                                                Dar de baja
                                            </Button>
                                        </>
                                    )}
                                    {item.lleva_vencimiento &&
                                        !item.por_pieza && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setAccion({
                                                        tipo: 'vencimiento',
                                                        item,
                                                    })
                                                }
                                            >
                                                <CalendarClock className="size-3.5" />
                                                Vencimiento
                                            </Button>
                                        )}
                                </div>
                            )}
                    </li>
                ))}
            </ul>

            <section className="flex flex-col gap-3">
                <h2 className="font-medium">
                    Traslados, devoluciones, bajas y saldo inicial
                </h2>
                {movimientos.length === 0 ? (
                    <p className="rounded-xl border border-dashed p-4 text-center text-sm text-muted-foreground">
                        Sin movimientos. Lo que salió del almacén para esta
                        unidad está en sus entregas.
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y rounded-xl border bg-card">
                        {movimientos.map((movimiento) => (
                            <li
                                key={movimiento.id}
                                className={cn(
                                    'flex items-start gap-2 px-4 py-3 text-sm',
                                    movimiento.anulado && 'opacity-60',
                                )}
                            >
                                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <span
                                        className={cn(
                                            'font-medium',
                                            movimiento.anulado &&
                                                'line-through',
                                        )}
                                    >
                                        {movimiento.entra ? '+' : '−'}
                                        {movimiento.cantidad} {movimiento.item}
                                        {movimiento.codigo &&
                                            ` · ${movimiento.codigo}`}
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                        {formatearFecha(movimiento.fecha)} ·{' '}
                                        {movimiento.tipo === 'traslado'
                                            ? movimiento.entra
                                                ? `llegó de ${movimiento.otra_placa ? formatearPlaca(movimiento.otra_placa) : '—'}`
                                                : `pasó a ${movimiento.otra_placa ? formatearPlaca(movimiento.otra_placa) : '—'}`
                                            : movimiento.tipo_label}
                                        {movimiento.usuario &&
                                            ` · ${movimiento.usuario}`}
                                    </span>
                                    {movimiento.motivo && (
                                        <span className="text-xs">
                                            {movimiento.motivo}
                                        </span>
                                    )}
                                    {movimiento.anulado && (
                                        <span className="text-xs text-destructive">
                                            Anulado:{' '}
                                            {movimiento.motivo_anulacion}
                                        </span>
                                    )}
                                </div>
                                {puedeAnular &&
                                    !movimiento.anulado &&
                                    movimiento.tipo !== 'saldo_inicial' && (
                                        <AnularDialog
                                            url={
                                                anularMovimiento(movimiento.id)
                                                    .url
                                            }
                                            titulo="Anular el movimiento"
                                            descripcion="No se borra: queda a la vista con el motivo, y las unidades vuelven a tener lo de antes."
                                        />
                                    )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section className="flex flex-col gap-3">
                <h2 className="font-medium">Levantamientos</h2>
                {conteos.length === 0 ? (
                    <p className="rounded-xl border border-dashed p-4 text-center text-sm text-muted-foreground">
                        Todavía no se hizo el levantamiento de esta unidad. Lo
                        que se encuentre queda como su saldo inicial.
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y rounded-xl border bg-card">
                        {conteos.map((conteo, indice) => (
                            <li
                                key={conteo.id}
                                className="flex items-start gap-2 px-4 py-3 text-sm"
                            >
                                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <span className="font-medium">
                                        {formatearFecha(conteo.fecha)}
                                        {indice === 0 && (
                                            <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                último
                                            </span>
                                        )}
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                        {conteo.detalles
                                            .map(
                                                (d) =>
                                                    `${d.item}: ${d.buenas}${d.danadas > 0 ? ` (+${d.danadas} dañadas)` : ''}${d.en_carreta && carreta.tipo === 'tracto' ? ' en la carreta' : ''}`,
                                            )
                                            .join(' · ')}
                                    </span>
                                    {conteo.detalles
                                        .filter((d) => d.nota)
                                        .map((d) => (
                                            <span
                                                key={d.item}
                                                className="text-xs"
                                            >
                                                {d.item}: {d.nota}
                                            </span>
                                        ))}
                                    <Fotos
                                        fotos={conteo.detalles.flatMap(
                                            (d) => d.fotos,
                                        )}
                                        de="el levantamiento"
                                    />
                                    {(conteo.conductor || conteo.carreta) && (
                                        <span className="text-xs">
                                            {[
                                                conteo.conductor &&
                                                    `Recibió ${conteo.conductor}`,
                                                conteo.entrego &&
                                                    `entregó ${conteo.entrego}`,
                                                conteo.carreta &&
                                                    carreta.tipo === 'tracto' &&
                                                    `con la carreta ${formatearPlaca(conteo.carreta)}`,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </span>
                                    )}
                                    {(conteo.observacion || conteo.usuario) && (
                                        <span className="text-xs">
                                            {[
                                                conteo.observacion,
                                                conteo.usuario,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </span>
                                    )}
                                    {conteo.faltaron.length > 0 && (
                                        <span className="text-xs font-medium text-red-700 dark:text-red-400">
                                            No apareció:{' '}
                                            {conteo.faltaron
                                                .map(
                                                    (f) =>
                                                        `${f.cantidad} de ${f.item}`,
                                                )
                                                .join(', ')}
                                            {conteo.entrego &&
                                                ` · estaba a cargo de ${conteo.entrego}`}
                                        </span>
                                    )}
                                    <ActaDelLevantamiento
                                        conteo={conteo}
                                        puedeSubir={puedeContar}
                                    />
                                </div>
                                {puedeContar && (
                                    <ConfirmarBorradoDialog
                                        url={
                                            equipamiento.destroy(conteo.id).url
                                        }
                                        titulo="¿Eliminar este levantamiento?"
                                        descripcion="Se borra del historial. Si fue el que fijó el saldo inicial y ya hubo traslados o bajas, no se puede."
                                        trigger={
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="-my-1 size-8"
                                                aria-label="Eliminar el levantamiento"
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        }
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {pieza && (
                <PiezaDialog
                    key={pieza.id}
                    pieza={pieza}
                    onCerrar={() => setPieza(null)}
                />
            )}

            {accion?.tipo === 'cambio' ? (
                <CambiarPiezaDialog
                    key={`cambio-${accion.item.id}`}
                    item={accion.item}
                    placa={placa}
                    listas={piezasEnAlmacen[accion.item.id] ?? []}
                    hoy={hoy}
                    onCerrar={() => setAccion(null)}
                />
            ) : accion?.tipo === 'recarga' ? (
                <RecargaDePiezaDialog
                    key={`recarga-${accion.item.id}`}
                    item={accion.item}
                    placa={placa}
                    hoy={hoy}
                    onCerrar={() => setAccion(null)}
                />
            ) : (
                accion && (
                    <AccionDialog
                        key={`${accion.tipo}-${accion.item.id}`}
                        accion={accion}
                        unidadId={carreta.id}
                        placa={placa}
                        unidades={unidades}
                        hoy={hoy}
                        onCerrar={() => setAccion(null)}
                    />
                )
            )}
        </div>
    );
}

/** Los datos de una pieza con código: qué es, su serie y cuándo vence. */
function PiezaDialog({
    pieza,
    onCerrar,
}: {
    pieza: PiezaEquipamiento;
    onCerrar: () => void;
}) {
    const { data, setData, put, processing, errors } = useForm({
        descripcion: pieza.descripcion ?? '',
        serie: pieza.serie ?? '',
        vence_el: pieza.vence_el ?? '',
    });

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();
        evento.stopPropagation();

        put(piezas.update(pieza.id).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={guardar} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle className="font-mono">
                            {pieza.codigo}
                        </DialogTitle>
                        <DialogDescription>
                            Este código va marcado en la pieza. Anota qué es
                            para reconocerla.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-1.5">
                        <Label htmlFor="pieza-descripcion">Qué es</Label>
                        <Input
                            id="pieza-descripcion"
                            placeholder="PQS de 6 kg, marca…"
                            maxLength={120}
                            value={data.descripcion}
                            onChange={(e) =>
                                setData('descripcion', e.target.value)
                            }
                        />
                        <InputError message={errors.descripcion} />
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="pieza-serie">
                                Serie (opcional)
                            </Label>
                            <Input
                                id="pieza-serie"
                                maxLength={60}
                                value={data.serie}
                                onChange={(e) =>
                                    setData('serie', e.target.value)
                                }
                            />
                            <InputError message={errors.serie} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="pieza-vence">Vence el</Label>
                            <Input
                                id="pieza-vence"
                                type="date"
                                value={data.vence_el}
                                onChange={(e) =>
                                    setData('vence_el', e.target.value)
                                }
                            />
                            <InputError message={errors.vence_el} />
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onCerrar}
                        >
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing && <Spinner />}
                            Guardar
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Las fotos en miniatura; tocar una la abre entera. */
/**
 * El acta de un levantamiento: se descarga, se firma en papel y se vuelve a
 * subir firmada (foto o PDF). Subir otra reemplaza la anterior.
 */
function ActaDelLevantamiento({
    conteo,
    puedeSubir,
}: {
    conteo: ConteoEquipamiento;
    puedeSubir: boolean;
}) {
    const campo = useRef<HTMLInputElement>(null);
    const [subiendo, setSubiendo] = useState(false);
    const [error, setError] = useState<string>();
    const enlace =
        'font-medium text-primary underline-offset-4 hover:underline';

    const subir = (archivo: File | undefined) => {
        if (!archivo) {
            return;
        }

        setError(undefined);
        router.post(
            firmada(conteo.id).url,
            { archivo },
            {
                preserveScroll: true,
                forceFormData: true,
                onStart: () => setSubiendo(true),
                onFinish: () => setSubiendo(false),
                onError: (errores) => setError(errores.archivo),
            },
        );
    };

    return (
        <div className="flex flex-col gap-1 pt-1">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                {/* Descargas: no son visitas de Inertia. */}
                <a href={acta(conteo.id).url} className={enlace}>
                    Acta (PDF)
                </a>
                <a
                    href={acta(conteo.id, { query: { fotos: 1 } }).url}
                    className={enlace}
                >
                    Acta con fotos
                </a>
                {conteo.acta_firmada && (
                    <a
                        href={conteo.acta_firmada}
                        target="_blank"
                        rel="noreferrer"
                        className={enlace}
                    >
                        Ver acta firmada
                    </a>
                )}
                {puedeSubir && (
                    <>
                        <button
                            type="button"
                            disabled={subiendo}
                            onClick={() => campo.current?.click()}
                            className={cn(enlace, 'disabled:opacity-50')}
                        >
                            {subiendo
                                ? 'Subiendo…'
                                : conteo.acta_firmada
                                  ? 'Cambiar acta firmada'
                                  : 'Subir acta firmada'}
                        </button>
                        <input
                            ref={campo}
                            type="file"
                            accept="image/*,application/pdf"
                            className="hidden"
                            aria-label={`Acta firmada del levantamiento del ${formatearFecha(conteo.fecha)}`}
                            onChange={(e) => {
                                subir(e.target.files?.[0]);
                                e.target.value = '';
                            }}
                        />
                    </>
                )}
            </div>
            <InputError message={error} />
        </div>
    );
}

function Fotos({ fotos, de }: { fotos: FotoEquipamiento[]; de: string }) {
    if (fotos.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-wrap gap-2">
            {fotos.map((foto) => (
                <a
                    key={foto.id}
                    href={foto.url}
                    target="_blank"
                    rel="noreferrer"
                    className="size-16 overflow-hidden rounded-md border"
                >
                    <img
                        src={foto.url}
                        alt={`Foto de ${de}`}
                        loading="lazy"
                        className="size-full object-cover"
                    />
                </a>
            ))}
        </div>
    );
}

/**
 * Pasar a otra unidad, devolver al almacén, dar de baja o anotar el
 * vencimiento de un ítem. Los tres primeros salen de lo asignado; el servidor
 * no deja sacar más.
 */
function AccionDialog({
    accion,
    unidadId,
    placa,
    unidades,
    hoy,
    onCerrar,
}: {
    accion: Accion;
    unidadId: number;
    placa: string;
    unidades: Props['unidades'];
    hoy: string;
    onCerrar: () => void;
}) {
    const { tipo, item } = accion;
    const { data, setData, post, put, transform, processing, errors } =
        useForm<{
            item_equipamiento_id: number;
            cantidad: string;
            pieza_equipamiento_id: number | null;
            fecha: string;
            vehiculo_destino_id: number | null;
            motivo: string;
            nota: string;
            vence_el: string;
            para_recargar: boolean;
        }>({
            item_equipamiento_id: item.id,
            cantidad:
                tipo === 'reposicion' ? String(Math.max(1, item.faltan)) : '1',
            pieza_equipamiento_id: item.piezas[0]?.id ?? null,
            fecha: hoy,
            vehiculo_destino_id: null,
            motivo: '',
            nota: '',
            vence_el: item.vence_el ?? '',
            // El extintor vencido vuelve para recargarse, no para entregarse.
            para_recargar:
                item.se_recarga &&
                (item.piezas[0]?.vencido || item.piezas[0]?.por_vencer) ===
                    true,
        });

    // Lo que se traslada o se da de baja sale de un fierro: el tracto o la
    // carreta que jala. La pieza lo dice sola; lo demás, se elige si hay en
    // los dos.
    const origenes = [
        { donde: 'el tracto', parte: item.partes.tracto },
        { donde: 'la carreta', parte: item.partes.carreta },
    ].flatMap(({ donde, parte }) =>
        parte !== null && parte.asignado > 0 ? [{ donde, ...parte }] : [],
    );
    const [origenElegido, setOrigenElegido] = useState(
        origenes[0]?.vehiculo_id ?? unidadId,
    );
    const origenId = item.por_pieza
        ? (item.piezas.find((una) => una.id === data.pieza_equipamiento_id)
              ?.vehiculo_id ?? origenElegido)
        : origenElegido;

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();
        evento.stopPropagation();

        const opciones = { preserveScroll: true, onSuccess: onCerrar };

        if (tipo === 'vencimiento') {
            transform((datos) => ({
                item_equipamiento_id: datos.item_equipamiento_id,
                vence_el: datos.vence_el,
            }));
            put(vencimiento(unidadId).url, opciones);

            return;
        }

        if (tipo === 'reposicion') {
            transform((datos) => ({
                item_equipamiento_id: datos.item_equipamiento_id,
                cantidad: datos.cantidad,
                nota: datos.nota || null,
            }));
            post(reposicionesRutas.store(unidadId).url, opciones);

            return;
        }

        transform((datos) => ({
            item_equipamiento_id: datos.item_equipamiento_id,
            cantidad: datos.cantidad,
            ...(item.por_pieza && {
                pieza_equipamiento_id: datos.pieza_equipamiento_id,
            }),
            fecha: datos.fecha,
            motivo: datos.motivo || null,
            ...(tipo === 'traslado' && {
                vehiculo_destino_id: datos.vehiculo_destino_id,
            }),
            ...(tipo === 'reingreso' &&
                item.se_recarga && { para_recargar: datos.para_recargar }),
        }));
        post(
            tipo === 'traslado'
                ? trasladar(origenId).url
                : tipo === 'reingreso'
                  ? reingresar(origenId).url
                  : darDeBaja(origenId).url,
            opciones,
        );
    };

    const titulo = {
        traslado: 'Pasar a otra unidad',
        baja: 'Dar de baja',
        reingreso: 'Devolver al almacén',
        vencimiento: 'Fecha de vencimiento',
        reposicion: 'Pedir reposición al almacén',
        // Estos dos tienen su propio diálogo.
        cambio: '',
        recarga: '',
    }[tipo];

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={guardar} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{titulo}</DialogTitle>
                        <DialogDescription>
                            {item.nombre} · {placa}
                            {tipo !== 'vencimiento' &&
                                ` tiene ${item.asignado}`}
                            {tipo === 'reposicion' &&
                                item.minimo !== null &&
                                ` y debe llevar ${item.minimo}`}
                        </DialogDescription>
                    </DialogHeader>

                    {tipo === 'reposicion' ? (
                        <>
                            <div className="grid gap-1.5">
                                <Label htmlFor="reposicion-cantidad">
                                    Cuántas pides
                                </Label>
                                <Input
                                    id="reposicion-cantidad"
                                    inputMode="numeric"
                                    value={data.cantidad}
                                    onChange={(e) =>
                                        setData(
                                            'cantidad',
                                            e.target.value.replace(/\D/g, ''),
                                        )
                                    }
                                    className="w-28"
                                />
                                <InputError
                                    message={
                                        errors.cantidad ??
                                        errors.item_equipamiento_id
                                    }
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="reposicion-nota">
                                    Nota para el almacén (opcional)
                                </Label>
                                <Textarea
                                    id="reposicion-nota"
                                    rows={2}
                                    maxLength={300}
                                    placeholder="Capacidad, tipo, por qué se pide…"
                                    value={data.nota}
                                    onChange={(e) =>
                                        setData('nota', e.target.value)
                                    }
                                />
                                <InputError message={errors.nota} />
                            </div>
                            <p className="text-xs text-muted-foreground">
                                El almacén lo ve en su «Por hacer»: si hay, lo
                                entrega con vale a nombre de {placa}; si no,
                                pide su compra.
                            </p>
                        </>
                    ) : tipo === 'vencimiento' ? (
                        <div className="grid gap-1.5">
                            <Label htmlFor="equipo-vence">Vence el</Label>
                            <Input
                                id="equipo-vence"
                                type="date"
                                value={data.vence_el}
                                onChange={(e) =>
                                    setData('vence_el', e.target.value)
                                }
                            />
                            <InputError
                                message={
                                    errors.vence_el ??
                                    errors.item_equipamiento_id
                                }
                            />
                        </div>
                    ) : (
                        <>
                            {tipo === 'reingreso' && (
                                <p className="text-xs text-muted-foreground">
                                    Solo lo que todavía sirve: entra al stock
                                    del almacén como segunda mano, para
                                    entregarlo a otra unidad antes de comprar.
                                    Lo que ya no sirve se da de baja.
                                </p>
                            )}
                            {tipo === 'reingreso' && item.se_recarga && (
                                <label className="flex items-start gap-2 text-sm">
                                    <Checkbox
                                        checked={data.para_recargar}
                                        onCheckedChange={(marcado) =>
                                            setData(
                                                'para_recargar',
                                                marcado === true,
                                            )
                                        }
                                        className="mt-0.5"
                                    />
                                    <span>
                                        Va a recarga
                                        <span className="block text-xs text-muted-foreground">
                                            No se le entrega a nadie hasta que
                                            vuelva recargado.
                                        </span>
                                    </span>
                                </label>
                            )}
                            {!item.por_pieza && origenes.length > 1 && (
                                <div className="grid gap-1.5">
                                    <Label htmlFor="equipo-origen">
                                        De dónde sale
                                    </Label>
                                    <select
                                        id="equipo-origen"
                                        value={origenElegido}
                                        onChange={(e) =>
                                            setOrigenElegido(
                                                Number(e.target.value),
                                            )
                                        }
                                        className="h-9 rounded-md border bg-background px-2 text-sm"
                                    >
                                        {origenes.map((origen) => (
                                            <option
                                                key={origen.vehiculo_id}
                                                value={origen.vehiculo_id}
                                            >
                                                De {origen.donde} (tiene{' '}
                                                {origen.asignado})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}
                            {tipo === 'traslado' && (
                                <div className="grid gap-1.5">
                                    <Label htmlFor="equipo-destino">
                                        A qué unidad pasa
                                    </Label>
                                    <SelectorBuscable
                                        id="equipo-destino"
                                        valor={data.vehiculo_destino_id}
                                        onCambio={(valor) =>
                                            setData(
                                                'vehiculo_destino_id',
                                                valor,
                                            )
                                        }
                                        etiqueta="Placa"
                                        opciones={unidades.map((unidad) => ({
                                            valor: unidad.id,
                                            etiqueta: formatearPlaca(
                                                unidad.placa,
                                            ),
                                            detalle: `${unidad.placa} ${unidad.tipo}`,
                                        }))}
                                        invalido={!!errors.vehiculo_destino_id}
                                    />
                                    <InputError
                                        message={errors.vehiculo_destino_id}
                                    />
                                </div>
                            )}
                            <div className="grid grid-cols-2 gap-3">
                                {item.por_pieza ? (
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="equipo-pieza">
                                            Cuál
                                        </Label>
                                        <select
                                            id="equipo-pieza"
                                            value={
                                                data.pieza_equipamiento_id ?? ''
                                            }
                                            onChange={(e) =>
                                                setData(
                                                    'pieza_equipamiento_id',
                                                    Number(e.target.value) ||
                                                        null,
                                                )
                                            }
                                            className="h-9 rounded-md border bg-background px-2 text-sm"
                                        >
                                            {item.piezas.length === 0 && (
                                                <option value="">
                                                    Sin código todavía
                                                </option>
                                            )}
                                            {item.piezas.map((una) => (
                                                <option
                                                    key={una.id}
                                                    value={una.id}
                                                >
                                                    {una.codigo}
                                                    {una.en_carreta &&
                                                        ' · en la carreta'}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError
                                            message={
                                                (
                                                    errors as Record<
                                                        string,
                                                        string | undefined
                                                    >
                                                ).pieza_equipamiento_id ??
                                                errors.cantidad
                                            }
                                        />
                                    </div>
                                ) : (
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="equipo-cantidad">
                                            Cantidad
                                        </Label>
                                        <Input
                                            id="equipo-cantidad"
                                            inputMode="numeric"
                                            value={data.cantidad}
                                            onChange={(e) =>
                                                setData(
                                                    'cantidad',
                                                    e.target.value.replace(
                                                        /\D/g,
                                                        '',
                                                    ),
                                                )
                                            }
                                        />
                                        <InputError message={errors.cantidad} />
                                    </div>
                                )}
                                <div className="grid gap-1.5">
                                    <Label htmlFor="equipo-fecha">Fecha</Label>
                                    <Input
                                        id="equipo-fecha"
                                        type="date"
                                        max={hoy}
                                        value={data.fecha}
                                        onChange={(e) =>
                                            setData('fecha', e.target.value)
                                        }
                                    />
                                    <InputError message={errors.fecha} />
                                </div>
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="equipo-motivo">
                                    {tipo === 'baja'
                                        ? 'Por qué se da de baja'
                                        : 'Observación (opcional)'}
                                </Label>
                                <Textarea
                                    id="equipo-motivo"
                                    rows={2}
                                    value={data.motivo}
                                    onChange={(e) =>
                                        setData('motivo', e.target.value)
                                    }
                                />
                                <InputError message={errors.motivo} />
                            </div>
                        </>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onCerrar}
                        >
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing && <Spinner />}
                            Guardar
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
