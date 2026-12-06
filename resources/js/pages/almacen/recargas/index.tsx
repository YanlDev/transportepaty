import { Head, Link, setLayoutProps, useForm } from '@inertiajs/react';
import { FireExtinguisher, Receipt, Send, Undo2 } from 'lucide-react';
import { useState } from 'react';
import recargas, {
    recibir,
} from '@/actions/App/Http/Controllers/Almacen/RecargaEquipamientoController';
import { show as equipamientoDeUnidad } from '@/actions/App/Http/Controllers/EquipamientoCarretaController';
import valesGasto from '@/actions/App/Http/Controllers/ValeGastoController';
import { AlmacenNav, migasAlmacen } from '@/components/almacen/almacen-nav';
import { ConfirmarBorradoDialog } from '@/components/confirmar-borrado-dialog';
import { EncabezadoPantalla } from '@/components/encabezado-pantalla';
import InputError from '@/components/input-error';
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
import { EstadoVacio } from '@/components/ui/estado-vacio';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { formatearFecha, formatearPlaca, formatearSoles } from '@/lib/format';
import type {
    PiezaEnAlmacen,
    RecargaDeEquipamiento,
} from '@/types/equipamiento';

type Props = {
    /** Los que siguen en una unidad y ya vencieron o vencen en un mes. */
    por_cambiar: {
        id: number;
        codigo: string;
        item: string;
        vehiculo_id: number;
        placa: string;
        vence_el: string;
        vencido: boolean;
    }[];
    /** Los que volvieron de una unidad y esperan que los lleven a recargar. */
    por_recargar: PiezaEnAlmacen[];
    /** Los que ya se pueden entregar a una unidad. */
    listas: PiezaEnAlmacen[];
    /** Los envíos que siguen donde el proveedor. */
    en_recarga: RecargaDeEquipamiento[];
    historial: RecargaDeEquipamiento[];
    puedeEnviar: boolean;
    puedeRecibir: boolean;
    puedePedirVale: boolean;
    categoriasDeGasto: { id: number; nombre: string }[];
    hoy: string;
};

/** Un año después, que es lo que dura una recarga. */
function unAnoDespues(fecha: string): string {
    const [ano, mes, dia] = fecha.split('-').map(Number);

    return `${ano + 1}-${String(mes).padStart(2, '0')}-${String(dia).padStart(2, '0')}`;
}

/**
 * Las recargas de extintores: lo que las unidades devolvieron vencido se le
 * lleva a un proveedor y, al volver con su fecha nueva, queda listo para
 * entregar. Abre con lo que hay que hacer: enviar y recibir.
 */
export default function RecargasIndex({
    por_cambiar: porCambiar,
    por_recargar: porRecargar,
    listas,
    en_recarga: enRecarga,
    historial,
    puedeEnviar,
    puedeRecibir,
    puedePedirVale,
    categoriasDeGasto,
    hoy,
}: Props) {
    const [marcadas, setMarcadas] = useState<number[]>([]);
    const [enviando, setEnviando] = useState(false);
    const [recibiendo, setRecibiendo] = useState<RecargaDeEquipamiento | null>(
        null,
    );
    const [pidiendoVale, setPidiendoVale] =
        useState<RecargaDeEquipamiento | null>(null);

    setLayoutProps({
        breadcrumbs: migasAlmacen({
            title: 'Recargas',
            href: recargas.index().url,
        }),
    });

    const marcar = (id: number, marcada: boolean) =>
        setMarcadas((antes) =>
            marcada ? [...antes, id] : antes.filter((otra) => otra !== id),
        );

    return (
        <div className="mx-auto flex h-full w-full max-w-[1100px] flex-1 flex-col gap-6 p-4 md:p-6">
            <Head title="Recargas de extintores" />

            <EncabezadoPantalla
                titulo="Recargas de extintores"
                descripcion="Los que las unidades devolvieron vencidos se envían a recargar y, al volver, quedan listos para entregar."
                icono={FireExtinguisher}
            />

            <AlmacenNav actual="recargas" />

            {porCambiar.length > 0 && (
                <section className="flex flex-col gap-3">
                    <h2 className="font-medium">
                        En las unidades: vencidos o por vencer (
                        {porCambiar.length})
                    </h2>
                    <ul className="flex flex-col divide-y rounded-xl border bg-card">
                        {porCambiar.map((una) => (
                            <li
                                key={una.id}
                                className="flex flex-wrap items-baseline gap-x-2 px-4 py-3 text-sm"
                            >
                                <span className="font-mono font-semibold">
                                    {una.codigo}
                                </span>
                                <Link
                                    href={
                                        equipamientoDeUnidad(una.vehiculo_id)
                                            .url
                                    }
                                    className="font-medium text-primary hover:underline"
                                >
                                    {formatearPlaca(una.placa)}
                                </Link>
                                <span
                                    className={
                                        una.vencido
                                            ? 'text-xs font-medium text-red-700 dark:text-red-400'
                                            : 'text-xs text-amber-700 dark:text-amber-400'
                                    }
                                >
                                    {una.vencido ? 'venció' : 'vence'} el{' '}
                                    {formatearFecha(una.vence_el)}
                                </span>
                            </li>
                        ))}
                    </ul>
                    <p className="text-xs text-muted-foreground">
                        Se cambian desde la ficha de la unidad, con «Cambiar por
                        otro».
                    </p>
                </section>
            )}

            <section className="flex flex-col gap-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 className="font-medium">
                        Por recargar
                        {porRecargar.length > 0 && ` (${porRecargar.length})`}
                    </h2>
                    {puedeEnviar && porRecargar.length > 0 && (
                        <div className="flex gap-2">
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() =>
                                    setMarcadas(
                                        marcadas.length === porRecargar.length
                                            ? []
                                            : porRecargar.map((una) => una.id),
                                    )
                                }
                            >
                                {marcadas.length === porRecargar.length
                                    ? 'Quitar todos'
                                    : 'Marcar todos'}
                            </Button>
                            <Button
                                size="sm"
                                disabled={marcadas.length === 0}
                                onClick={() => setEnviando(true)}
                            >
                                <Send className="size-3.5" />
                                Enviar a recargar
                                {marcadas.length > 0 && ` (${marcadas.length})`}
                            </Button>
                        </div>
                    )}
                </div>
                {porRecargar.length === 0 ? (
                    <EstadoVacio tamano="sm">
                        Nada espera recarga. Lo que una unidad cambia por otro
                        aparece acá.
                    </EstadoVacio>
                ) : (
                    <ul className="flex flex-col divide-y rounded-xl border bg-card">
                        {porRecargar.map((una) => (
                            <li key={una.id}>
                                <label className="flex items-center gap-3 px-4 py-3 text-sm">
                                    {puedeEnviar && (
                                        <Checkbox
                                            checked={marcadas.includes(una.id)}
                                            onCheckedChange={(marcada) =>
                                                marcar(una.id, marcada === true)
                                            }
                                        />
                                    )}
                                    <PiezaLinea pieza={una} hoy={hoy} />
                                </label>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section className="flex flex-col gap-3">
                <h2 className="font-medium">
                    En recarga
                    {enRecarga.length > 0 && ` (${enRecarga.length})`}
                </h2>
                {enRecarga.length === 0 ? (
                    <EstadoVacio tamano="sm">
                        No hay nada donde el proveedor.
                    </EstadoVacio>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {enRecarga.map((envio) => (
                            <li
                                key={envio.id}
                                className="flex flex-col gap-3 rounded-xl border bg-card p-4"
                            >
                                <EnvioCabecera envio={envio} />
                                <div className="flex flex-wrap gap-2">
                                    {puedeRecibir && (
                                        <Button
                                            size="sm"
                                            onClick={() => setRecibiendo(envio)}
                                        >
                                            Recibir recargados
                                        </Button>
                                    )}
                                    {puedePedirVale && envio.vale === null && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setPidiendoVale(envio)
                                            }
                                        >
                                            <Receipt className="size-3.5" />
                                            Pedir el vale de gasto
                                        </Button>
                                    )}
                                    {puedeEnviar && envio.vale === null && (
                                        <ConfirmarBorradoDialog
                                            url={recargas.destroy(envio.id).url}
                                            titulo={`Deshacer el envío ${envio.numero}`}
                                            descripcion="Sus extintores vuelven a estar por recargar, como si no se hubieran enviado."
                                            etiquetaAccion="Deshacer"
                                            trigger={
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                >
                                                    <Undo2 className="size-3.5" />
                                                    Deshacer
                                                </Button>
                                            }
                                        />
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <section className="flex flex-col gap-3">
                <h2 className="font-medium">
                    Listos para entregar
                    {listas.length > 0 && ` (${listas.length})`}
                </h2>
                {listas.length === 0 ? (
                    <EstadoVacio tamano="sm">
                        No hay ninguno recargado en el almacén. Los nuevos que
                        se compran están en el stock, sin código todavía.
                    </EstadoVacio>
                ) : (
                    <ul className="flex flex-col divide-y rounded-xl border bg-card">
                        {listas.map((una) => (
                            <li
                                key={una.id}
                                className="flex items-center gap-3 px-4 py-3 text-sm"
                            >
                                <PiezaLinea pieza={una} hoy={hoy} />
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {historial.length > 0 && (
                <section className="flex flex-col gap-3">
                    <h2 className="font-medium">Últimas recargas</h2>
                    <ul className="flex flex-col divide-y rounded-xl border bg-card">
                        {historial.map((envio) => (
                            <li key={envio.id} className="px-4 py-3">
                                <EnvioCabecera envio={envio} />
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {enviando && (
                <EnviarDialog
                    piezas={porRecargar.filter((una) =>
                        marcadas.includes(una.id),
                    )}
                    hoy={hoy}
                    onCerrar={(enviado) => {
                        setEnviando(false);

                        if (enviado) {
                            setMarcadas([]);
                        }
                    }}
                />
            )}
            {recibiendo && (
                <RecibirDialog
                    key={recibiendo.id}
                    envio={recibiendo}
                    hoy={hoy}
                    onCerrar={() => setRecibiendo(null)}
                />
            )}
            {pidiendoVale && (
                <ValeDeRecargaDialog
                    key={pidiendoVale.id}
                    envio={pidiendoVale}
                    categorias={categoriasDeGasto}
                    onCerrar={() => setPidiendoVale(null)}
                />
            )}
        </div>
    );
}

/** «EX-014 · Extintor · vencía el 02/11/2026 · estuvo en VEP-897». */
function PiezaLinea({ pieza, hoy }: { pieza: PiezaEnAlmacen; hoy: string }) {
    return (
        <span className="flex min-w-0 flex-1 flex-wrap items-baseline gap-x-2">
            <span className="font-mono font-semibold">{pieza.codigo}</span>
            <span>{pieza.item}</span>
            <span className="text-xs text-muted-foreground">
                {[
                    pieza.vence_el
                        ? `${pieza.vence_el < hoy ? 'venció' : 'vence'} el ${formatearFecha(pieza.vence_el)}`
                        : 'sin vencimiento anotado',
                    pieza.vino_de
                        ? `estuvo en ${formatearPlaca(pieza.vino_de)}`
                        : null,
                    pieza.descripcion,
                ]
                    .filter(Boolean)
                    .join(' · ')}
            </span>
        </span>
    );
}

/** El envío en una mirada: a quién, cuándo, cuáles y su vale. */
function EnvioCabecera({ envio }: { envio: RecargaDeEquipamiento }) {
    return (
        <div className="flex flex-col gap-1 text-sm">
            <div className="flex flex-wrap items-baseline gap-x-2">
                <span className="font-mono font-semibold">{envio.numero}</span>
                <span className="font-medium">{envio.proveedor}</span>
                <span className="text-xs text-muted-foreground">
                    enviado el {formatearFecha(envio.enviado_el)}
                    {envio.recibido_el &&
                        ` · volvió el ${formatearFecha(envio.recibido_el)}`}
                    {envio.costo !== null &&
                        ` · ${formatearSoles(envio.costo)}`}
                </span>
            </div>
            <p className="text-xs text-muted-foreground">
                {envio.piezas
                    .map(
                        (una) =>
                            `${una.codigo}${una.vence_el ? ` (vence ${formatearFecha(una.vence_el)})` : ''}`,
                    )
                    .join(', ')}
            </p>
            {envio.observacion && (
                <p className="text-xs">{envio.observacion}</p>
            )}
            {envio.vale && (
                <p className="text-xs">
                    Vale{' '}
                    <Link
                        href={valesGasto.show(envio.vale.id).url}
                        className="font-medium text-primary hover:underline"
                    >
                        {envio.vale.numero}
                    </Link>{' '}
                    · {formatearSoles(envio.vale.monto)} ·{' '}
                    {envio.vale.situacion}
                </p>
            )}
        </div>
    );
}

function EnviarDialog({
    piezas,
    hoy,
    onCerrar,
}: {
    piezas: PiezaEnAlmacen[];
    hoy: string;
    onCerrar: (enviado: boolean) => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        piezas: piezas.map((una) => una.id),
        proveedor: '',
        fecha: hoy,
        observacion: '',
    });

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(recargas.store().url, {
            preserveScroll: true,
            onSuccess: () => onCerrar(true),
        });
    };

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar(false)}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={guardar} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Enviar a recargar</DialogTitle>
                        <DialogDescription>
                            {piezas.map((una) => una.codigo).join(', ')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-1.5">
                        <Label htmlFor="envio-proveedor">
                            A qué proveedor se llevan
                        </Label>
                        <Input
                            id="envio-proveedor"
                            value={data.proveedor}
                            maxLength={150}
                            onChange={(e) =>
                                setData('proveedor', e.target.value)
                            }
                        />
                        <InputError
                            message={errors.proveedor ?? errors.piezas}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="envio-fecha">Fecha</Label>
                        <Input
                            id="envio-fecha"
                            type="date"
                            max={hoy}
                            value={data.fecha}
                            onChange={(e) => setData('fecha', e.target.value)}
                            className="w-44"
                        />
                        <InputError message={errors.fecha} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="envio-observacion">
                            Observación (opcional)
                        </Label>
                        <Textarea
                            id="envio-observacion"
                            rows={2}
                            maxLength={500}
                            value={data.observacion}
                            onChange={(e) =>
                                setData('observacion', e.target.value)
                            }
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onCerrar(false)}
                        >
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing && <Spinner />}
                            Enviar
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RecibirDialog({
    envio,
    hoy,
    onCerrar,
}: {
    envio: RecargaDeEquipamiento;
    hoy: string;
    onCerrar: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm<{
        fecha: string;
        costo: string;
        vencimientos: Record<number, string>;
    }>({
        fecha: hoy,
        costo: envio.vale ? String(envio.vale.monto) : '',
        // Una recarga dura un año: se propone, y se corrige la que no.
        vencimientos: Object.fromEntries(
            envio.piezas.map((una) => [una.id, unAnoDespues(hoy)]),
        ),
    });
    const errores = errors as Record<string, string | undefined>;

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(recibir(envio.id).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={guardar} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Recibir {envio.numero}</DialogTitle>
                        <DialogDescription>
                            Volvieron de {envio.proveedor}. Pon hasta cuándo
                            vale cada uno, como dice su tarjeta.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="recibir-fecha">Volvieron el</Label>
                            <Input
                                id="recibir-fecha"
                                type="date"
                                max={hoy}
                                value={data.fecha}
                                onChange={(e) =>
                                    setData('fecha', e.target.value)
                                }
                            />
                            <InputError message={errors.fecha} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="recibir-costo">
                                Costo total (opcional)
                            </Label>
                            <Input
                                id="recibir-costo"
                                inputMode="decimal"
                                placeholder="S/"
                                value={data.costo}
                                onChange={(e) =>
                                    setData(
                                        'costo',
                                        e.target.value.replace(/[^\d.]/g, ''),
                                    )
                                }
                            />
                            <InputError message={errors.costo} />
                        </div>
                    </div>
                    <ul className="flex flex-col gap-2">
                        {envio.piezas.map((una) => (
                            <li
                                key={una.id}
                                className="grid grid-cols-[1fr_auto] items-center gap-3"
                            >
                                <Label
                                    htmlFor={`recibir-vence-${una.id}`}
                                    className="font-mono"
                                >
                                    {una.codigo}
                                </Label>
                                <Input
                                    id={`recibir-vence-${una.id}`}
                                    type="date"
                                    value={data.vencimientos[una.id] ?? ''}
                                    onChange={(e) =>
                                        setData('vencimientos', {
                                            ...data.vencimientos,
                                            [una.id]: e.target.value,
                                        })
                                    }
                                    className="w-44"
                                />
                                <InputError
                                    className="col-span-2"
                                    message={errores[`vencimientos.${una.id}`]}
                                />
                            </li>
                        ))}
                    </ul>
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
                            Recibir
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * El vale de gasto de la recarga, pedido desde el envío: es el mismo vale de
 * siempre (gerencia lo aprueba y después se paga), solo que queda enlazado
 * al envío.
 */
function ValeDeRecargaDialog({
    envio,
    categorias,
    onCerrar,
}: {
    envio: RecargaDeEquipamiento;
    categorias: Props['categoriasDeGasto'];
    onCerrar: () => void;
}) {
    const codigos = envio.piezas.map((una) => una.codigo).join(', ');
    const { data, setData, post, transform, processing, errors } = useForm({
        recarga_equipamiento_id: envio.id,
        categoria_gasto_id:
            categorias.find((una) =>
                /equipamiento de unidades/i.test(una.nombre),
            )?.id ??
            categorias.find((una) => /servicio/i.test(una.nombre))?.id ??
            categorias[0]?.id ??
            0,
        concepto: `Recarga de ${envio.piezas.length} ${envio.piezas.length === 1 ? 'extintor' : 'extintores'} (${envio.numero})`,
        motivo: `Recarga de ${codigos}, enviados el ${formatearFecha(envio.enviado_el)}.`,
        monto: '',
        beneficiario: envio.proveedor,
        ruc: '',
    });

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();
        transform((datos) => ({ ...datos, ruc: datos.ruc || null }));
        post(valesGasto.store().url, { onSuccess: onCerrar });
    };

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={guardar} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Pedir el vale de gasto</DialogTitle>
                        <DialogDescription>
                            Para pagar la recarga del envío {envio.numero}.
                            Gerencia lo aprueba como cualquier otro vale.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="vale-monto">Monto (S/)</Label>
                            <Input
                                id="vale-monto"
                                inputMode="decimal"
                                value={data.monto}
                                onChange={(e) =>
                                    setData(
                                        'monto',
                                        e.target.value.replace(/[^\d.]/g, ''),
                                    )
                                }
                            />
                            <InputError message={errors.monto} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="vale-categoria">Categoría</Label>
                            <select
                                id="vale-categoria"
                                value={data.categoria_gasto_id}
                                onChange={(e) =>
                                    setData(
                                        'categoria_gasto_id',
                                        Number(e.target.value),
                                    )
                                }
                                className="h-9 rounded-md border bg-background px-2 text-sm"
                            >
                                {categorias.map((una) => (
                                    <option key={una.id} value={una.id}>
                                        {una.nombre}
                                    </option>
                                ))}
                            </select>
                            <InputError message={errors.categoria_gasto_id} />
                        </div>
                    </div>
                    <div className="grid grid-cols-[1fr_9rem] gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="vale-beneficiario">
                                A quién se le paga
                            </Label>
                            <Input
                                id="vale-beneficiario"
                                value={data.beneficiario}
                                onChange={(e) =>
                                    setData('beneficiario', e.target.value)
                                }
                            />
                            <InputError message={errors.beneficiario} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="vale-ruc">RUC (opcional)</Label>
                            <Input
                                id="vale-ruc"
                                inputMode="numeric"
                                maxLength={11}
                                value={data.ruc}
                                onChange={(e) =>
                                    setData(
                                        'ruc',
                                        e.target.value.replace(/\D/g, ''),
                                    )
                                }
                            />
                            <InputError message={errors.ruc} />
                        </div>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="vale-concepto">Qué se paga</Label>
                        <Input
                            id="vale-concepto"
                            value={data.concepto}
                            onChange={(e) =>
                                setData('concepto', e.target.value)
                            }
                        />
                        <InputError message={errors.concepto} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="vale-motivo">Para qué</Label>
                        <Textarea
                            id="vale-motivo"
                            rows={2}
                            value={data.motivo}
                            onChange={(e) => setData('motivo', e.target.value)}
                        />
                        <InputError message={errors.motivo} />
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
                            Pedir el vale
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
