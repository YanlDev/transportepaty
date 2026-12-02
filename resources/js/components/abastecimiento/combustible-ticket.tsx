import { useForm } from '@inertiajs/react';
import { Ban, Fuel, Pencil, Receipt } from 'lucide-react';
import { useState } from 'react';
import abastecimiento from '@/actions/App/Http/Controllers/AbastecimientoController';
import { galones, soles } from '@/components/abastecimiento/barra-combustible';
import { CampoArchivo } from '@/components/campo-archivo';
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
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { formatearFecha } from '@/lib/format';
import { cn } from '@/lib/utils';
import type {
    CombustibleDelTicket,
    PuntoRegistro,
    RutaDelTramo,
    TramoCombustible,
    VueltaAbastecimiento,
} from '@/types/abastecimiento';

/** El mismo tope del servidor: más que esto sobre el último km es un dígito de más. */
const SALTO_MAXIMO_KM = 500_000;

const km = (valor: number): string => valor.toLocaleString('es-PE');

function hoy(): string {
    const ahora = new Date();
    const mes = String(ahora.getMonth() + 1).padStart(2, '0');
    const dia = String(ahora.getDate()).padStart(2, '0');

    return `${ahora.getFullYear()}-${mes}-${dia}`;
}

const nombreTramo = (sentido: 'ida' | 'regreso') =>
    sentido === 'ida' ? 'Ida' : 'Vuelta';

/** Qué diálogo del combustible del ticket está abierto. */
export type AccionCombustible =
    | {
          tipo: 'variante';
          codigo: string | null;
          ruta: RutaDelTramo;
      }
    | { tipo: 'despacho'; registro: CombustibleDelTicket }
    | { tipo: 'precio'; registro: CombustibleDelTicket }
    | { tipo: 'editar'; registro: CombustibleDelTicket }
    | { tipo: 'anular'; registro: CombustibleDelTicket };

/** El valor del selector de punto para un grifo fuera de la lista. */
const OTRO_PUNTO = 'otro';

/**
 * Las rutas de cada tramo, como se eligieron al programar: son lo autorizado.
 * Si a una le falta la variante (la dotación por peso), se elige acá; el
 * sistema sugiere la que corresponde al peso de las GR. La ruta no se cambia
 * acá: eso es de programación.
 */
export function RutasDelTicket({
    codigo,
    tramos,
    puedeElegirVariante,
    onAccion,
}: {
    codigo: string | null;
    tramos: TramoCombustible[];
    puedeElegirVariante: boolean;
    onAccion: (accion: AccionCombustible) => void;
}) {
    return (
        <ul className="flex flex-col gap-2">
            {tramos.map((tramo) => (
                <li
                    key={tramo.sentido}
                    className="flex flex-col gap-1.5 rounded-lg border p-2"
                >
                    <span className="flex items-center justify-between gap-2">
                        <span className="text-xs font-semibold">
                            {nombreTramo(tramo.sentido)}
                        </span>
                        <span className="text-[11px] text-muted-foreground tabular-nums">
                            {tramo.previsto === null
                                ? (tramo.pendiente ?? 'Sin tope')
                                : `Tope ${galones(tramo.previsto)}`}
                        </span>
                    </span>
                    {tramo.rutas.length === 0 && (
                        <span className="text-xs text-amber-700 dark:text-amber-400">
                            Sin ruta: se elige al programar el ticket.
                        </span>
                    )}
                    {tramo.rutas.map((ruta) => (
                        <span
                            key={ruta.id}
                            className="flex flex-wrap items-center justify-between gap-2"
                        >
                            <span className="truncate rounded bg-muted px-1.5 py-0.5 text-xs font-medium">
                                {ruta.es_complemento && '+ '}
                                {ruta.nombre}
                                {ruta.variante && ` · ${ruta.variante}`}
                            </span>
                            {ruta.variante_pendiente ? (
                                puedeElegirVariante ? (
                                    <Button
                                        size="sm"
                                        onClick={() =>
                                            onAccion({
                                                tipo: 'variante',
                                                codigo,
                                                ruta,
                                            })
                                        }
                                    >
                                        Elegir variante
                                    </Button>
                                ) : (
                                    <span className="text-xs text-amber-700 dark:text-amber-400">
                                        Falta la variante
                                    </span>
                                )
                            ) : (
                                <span className="text-[11px] text-muted-foreground tabular-nums">
                                    {ruta.tope === null
                                        ? 'galones por definir'
                                        : galones(ruta.tope)}
                                </span>
                            )}
                        </span>
                    ))}
                </li>
            ))}
        </ul>
    );
}

/**
 * Cada combustible autorizado del ticket, con su voucher (lo que de verdad
 * cargó, a qué precio y con qué km) o el botón para registrarlo. Los
 * anulados quedan tachados, con su motivo.
 *
 * Quien registra (`puedeGestionar`) carga el voucher una vez y después solo
 * corrige el precio; editar, corregir el voucher y anular es de quien
 * corrige registros (`puedeCorregir`).
 */
export function CombustiblesDelTicket({
    registros,
    puedeGestionar,
    puedeCorregir = false,
    onAccion,
}: {
    registros: CombustibleDelTicket[];
    puedeGestionar: boolean;
    puedeCorregir?: boolean;
    onAccion: (accion: AccionCombustible) => void;
}) {
    if (registros.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                Todavía no se autorizó combustible.
            </p>
        );
    }

    return (
        <ul className="flex flex-col divide-y rounded-lg border">
            {registros.map((registro) => (
                <li
                    key={registro.id}
                    className={cn(
                        'flex flex-col gap-1 p-2 text-sm',
                        registro.anulado && 'text-muted-foreground',
                    )}
                >
                    <div className="flex items-start justify-between gap-2">
                        <span className="flex flex-col">
                            <span
                                className={cn(
                                    registro.anulado && 'line-through',
                                )}
                            >
                                <Fuel className="mr-1 inline size-3.5" />
                                {registro.tanque_lleno
                                    ? 'Tanque full'
                                    : galones(registro.galones)}{' '}
                                · {registro.punto ?? 'Sin punto'}
                            </span>
                            <span className="text-[11px] text-muted-foreground">
                                {formatearFecha(registro.fecha)}
                                {registro.sentido &&
                                    ` · ${nombreTramo(registro.sentido)}`}
                                {registro.registrado_por &&
                                    ` · ${registro.registrado_por}`}
                            </span>
                        </span>
                        {(puedeGestionar || puedeCorregir) &&
                            !registro.anulado && (
                                <span className="flex shrink-0 gap-1">
                                    {!registro.despacho ? (
                                        <Button
                                            size="sm"
                                            // Solo el tanque full lo necesita:
                                            // en el resto es opcional.
                                            variant={
                                                registro.tanque_lleno
                                                    ? 'outline'
                                                    : 'ghost'
                                            }
                                            title={
                                                registro.tanque_lleno
                                                    ? 'Anotar los galones que entraron'
                                                    : 'Opcional: los galones exactos, el kilometraje y la foto del voucher'
                                            }
                                            onClick={() =>
                                                onAccion({
                                                    tipo: 'despacho',
                                                    registro,
                                                })
                                            }
                                        >
                                            <Receipt className="size-3.5" />
                                            {registro.tanque_lleno
                                                ? 'Anotar galones'
                                                : 'Voucher'}
                                        </Button>
                                    ) : puedeCorregir ? (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() =>
                                                onAccion({
                                                    tipo: 'despacho',
                                                    registro,
                                                })
                                            }
                                        >
                                            <Receipt className="size-3.5" />
                                            Corregir voucher
                                        </Button>
                                    ) : (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() =>
                                                onAccion({
                                                    tipo: 'precio',
                                                    registro,
                                                })
                                            }
                                        >
                                            <Receipt className="size-3.5" />
                                            Precio
                                        </Button>
                                    )}
                                    {puedeCorregir && (
                                        <>
                                            <Button
                                                size="icon"
                                                variant="ghost"
                                                aria-label="Editar"
                                                title="Editar la carga"
                                                onClick={() =>
                                                    onAccion({
                                                        tipo: 'editar',
                                                        registro,
                                                    })
                                                }
                                            >
                                                <Pencil className="size-3.5" />
                                            </Button>
                                            <Button
                                                size="icon"
                                                variant="ghost"
                                                aria-label="Anular"
                                                title="Anular"
                                                onClick={() =>
                                                    onAccion({
                                                        tipo: 'anular',
                                                        registro,
                                                    })
                                                }
                                            >
                                                <Ban className="size-3.5" />
                                            </Button>
                                        </>
                                    )}
                                </span>
                            )}
                    </div>
                    {registro.motivo_exceso && (
                        <span className="text-[11px] text-amber-700 dark:text-amber-400">
                            Pasó el tope: {registro.motivo_exceso}
                        </span>
                    )}
                    {registro.anulado ? (
                        <span className="text-[11px]">
                            Anulado
                            {registro.anulado.por &&
                                ` por ${registro.anulado.por}`}
                            {registro.anulado.motivo &&
                                `: ${registro.anulado.motivo}`}
                        </span>
                    ) : registro.despacho ? (
                        <span className="text-[11px] text-emerald-700 tabular-nums dark:text-emerald-400">
                            Voucher: {galones(registro.despacho.galones)} ×{' '}
                            {registro.despacho.precio_galon?.toFixed(3)} ={' '}
                            {soles(registro.despacho.importe)}
                            {registro.despacho.kilometraje !== null &&
                                ` · ${registro.despacho.kilometraje.toLocaleString('es-PE')} km`}
                            {registro.foto_voucher && (
                                <>
                                    {' · '}
                                    <a
                                        href={registro.foto_voucher}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="underline underline-offset-2"
                                    >
                                        foto
                                    </a>
                                </>
                            )}
                        </span>
                    ) : registro.tanque_lleno ? (
                        <span className="text-[11px] text-amber-700 dark:text-amber-400">
                            Falta anotar los galones que entraron y el
                            kilometraje
                        </span>
                    ) : (
                        <span className="text-[11px] text-muted-foreground tabular-nums">
                            {registro.precio_autorizado !== null &&
                            registro.costo !== null
                                ? `${galones(registro.galones)} × ${registro.precio_autorizado.toFixed(3)} = ${soles(registro.costo)} · sin voucher`
                                : 'Sin voucher'}
                        </span>
                    )}
                </li>
            ))}
        </ul>
    );
}

/** Los diálogos del combustible del ticket, según la acción. */
export function DialogoCombustible({
    accion,
    puntos,
    vueltas = [],
    vouchersPendientes = 0,
    onCerrar,
}: {
    accion: AccionCombustible;
    puntos: PuntoRegistro[];
    /** Los tickets de la página: de ahí sale de qué unidad es el voucher. */
    vueltas?: VueltaAbastecimiento[];
    /** Cuántos tanques full siguen sin galones, contando este si lo es. */
    vouchersPendientes?: number;
    onCerrar: () => void;
}) {
    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="flex flex-col overflow-hidden md:max-h-[85dvh] md:max-w-md">
                {accion.tipo === 'variante' && (
                    <FormVariante accion={accion} onCerrar={onCerrar} />
                )}
                {accion.tipo === 'despacho' && (
                    <FormDespacho
                        registro={accion.registro}
                        puntos={puntos}
                        vuelta={
                            vueltas.find((vuelta) =>
                                vuelta.abastecimientos.some(
                                    (otro) => otro.id === accion.registro.id,
                                ),
                            ) ?? null
                        }
                        vouchersPendientes={vouchersPendientes}
                        onCerrar={onCerrar}
                    />
                )}
                {accion.tipo === 'precio' && (
                    <FormPrecio
                        registro={accion.registro}
                        onCerrar={onCerrar}
                    />
                )}
                {accion.tipo === 'editar' && (
                    <FormEditar
                        registro={accion.registro}
                        puntos={puntos}
                        onCerrar={onCerrar}
                    />
                )}
                {accion.tipo === 'anular' && (
                    <FormAnular
                        registro={accion.registro}
                        onCerrar={onCerrar}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * La variante de una ruta del ticket: la dotación según el peso. Viene
 * puesta la que corresponde al peso de las GR, si ya hay.
 */
function FormVariante({
    accion,
    onCerrar,
}: {
    accion: Extract<AccionCombustible, { tipo: 'variante' }>;
    onCerrar: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        variante_ruta_id: accion.ruta.sugerida,
    });

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(abastecimiento.elegirVariante(accion.ruta.id).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <>
            <DialogHeader>
                <DialogTitle>
                    {accion.ruta.nombre} · {accion.codigo}
                </DialogTitle>
                <DialogDescription>
                    La dotación depende del peso de la carga. Elige la variante:
                    desde ahí el tramo tiene tope.
                </DialogDescription>
            </DialogHeader>

            <form
                id="elegir-variante"
                onSubmit={enviar}
                className="flex flex-col gap-4 px-1"
            >
                <Field
                    label="Variante"
                    error={errors.variante_ruta_id}
                    required
                    ayuda={
                        accion.ruta.sugerida !== null
                            ? 'Viene puesta la que corresponde al peso de las GR.'
                            : 'Todavía no hay GR para saber el peso.'
                    }
                >
                    {() => (
                        <Select
                            value={
                                data.variante_ruta_id
                                    ? String(data.variante_ruta_id)
                                    : undefined
                            }
                            onValueChange={(valor) =>
                                setData('variante_ruta_id', Number(valor))
                            }
                        >
                            <SelectTrigger className="w-full">
                                <SelectValue placeholder="Elegir…" />
                            </SelectTrigger>
                            <SelectContent>
                                {accion.ruta.variantes.map((variante) => (
                                    <SelectItem
                                        key={variante.id}
                                        value={String(variante.id)}
                                    >
                                        {variante.nombre}
                                        {variante.id === accion.ruta.sugerida &&
                                            ' (según el peso)'}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    )}
                </Field>
            </form>

            <DialogFooter>
                <Button
                    type="submit"
                    form="elegir-variante"
                    disabled={processing || !data.variante_ruta_id}
                >
                    Guardar variante
                </Button>
            </DialogFooter>
        </>
    );
}

/**
 * El voucher del grifo: los galones que de verdad cargó (puede ser distinto
 * de lo registrado), el precio, el kilometraje y, si se tiene, la foto. Es
 * opcional, salvo en el tanque full, que sin él no tiene galones. El precio
 * se propone con el último que se pagó en ese punto.
 */
function FormDespacho({
    registro,
    puntos,
    vuelta,
    vouchersPendientes,
    onCerrar,
}: {
    registro: CombustibleDelTicket;
    puntos: PuntoRegistro[];
    /** El ticket del voucher, si la página lo tiene: de ahí salen el tope y el último km. */
    vuelta: VueltaAbastecimiento | null;
    vouchersPendientes: number;
    onCerrar: () => void;
}) {
    const ultimoPrecio = puntos.find(
        (punto) => punto.id === registro.punto_id,
    )?.ultimo_precio;
    const [preparando, setPreparando] = useState(false);
    const { data, setData, post, transform, processing, progress, errors } =
        useForm<{
            galones_despachados: string;
            precio_galon: string;
            kilometraje: string;
            despachado_el: string;
            foto_voucher: File | null;
            confirmar_capacidad: boolean;
        }>({
            galones_despachados: registro.tanque_lleno
                ? registro.despacho
                    ? String(registro.despacho.galones)
                    : ''
                : String(registro.despacho?.galones ?? registro.galones),
            precio_galon: String(
                registro.despacho?.precio_galon ??
                    registro.precio_autorizado ??
                    ultimoPrecio ??
                    '',
            ),
            kilometraje: registro.despacho?.kilometraje
                ? String(registro.despacho.kilometraje)
                : '',
            despachado_el: registro.despacho?.fecha ?? hoy(),
            foto_voucher: null,
            confirmar_capacidad: false,
        });
    // El servidor avisa si no cabe en el tanque de la marca: se confirma.
    const noCabe = (errors.galones_despachados ?? '').startsWith('No cabe');
    const importe =
        data.galones_despachados !== '' && data.precio_galon !== ''
            ? Number(data.galones_despachados) * Number(data.precio_galon)
            : null;
    const diferencia =
        !registro.tanque_lleno && data.galones_despachados !== ''
            ? Number(data.galones_despachados) - registro.galones
            : 0;

    // Lo que queda del tope del tramo con lo que diga este voucher: lo que
    // ya contaba este registro sale y entra lo que se está escribiendo.
    const tramo =
        vuelta?.tramos.find((opcion) => opcion.sentido === registro.sentido) ??
        null;
    const yaContaba = registro.despacho?.galones ?? registro.galones;
    const queda =
        tramo?.previsto != null && data.galones_despachados !== ''
            ? tramo.previsto -
              (tramo.registrado - yaContaba) -
              Number(data.galones_despachados)
            : null;

    // El mismo aviso del servidor, antes de guardar: el km de hoy no puede
    // ser menor que el último ni pasarlo por más del tope. Un voucher de una
    // fecha pasada lo decide el servidor, que conoce lo anotado en medio.
    const ultimoKm = vuelta?.ultimo_km ?? null;
    const kmEscrito = data.kilometraje === '' ? null : Number(data.kilometraje);
    const esDeHoy = data.despachado_el === hoy();
    const avisoKm =
        ultimoKm === null ||
        kmEscrito === null ||
        kmEscrito === registro.despacho?.kilometraje
            ? null
            : kmEscrito - ultimoKm.km > SALTO_MAXIMO_KM
              ? `Son más de ${km(SALTO_MAXIMO_KM)} km sobre el último (${km(ultimoKm.km)}): revisa si sobra un dígito.`
              : esDeHoy && kmEscrito < ultimoKm.km
                ? `Es menor que el último km anotado (${km(ultimoKm.km)}).`
                : null;
    // Solo los tanques full quedan pendientes de su voucher.
    const quedanDespues =
        registro.despacho === null && registro.tanque_lleno
            ? vouchersPendientes - 1
            : null;

    // Con la foto va como formulario con archivo: PUT por POST.
    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        transform((datos) => ({ ...datos, _method: 'put' }));
        post(abastecimiento.despacho(registro.id).url, {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <>
            <DialogHeader>
                <DialogTitle>
                    Voucher
                    {vuelta ? ` de ${vuelta.tracto.placa}` : ''} ·{' '}
                    {registro.punto ?? 'Sin punto'}
                </DialogTitle>
                <DialogDescription>
                    {vuelta?.codigo ? `${vuelta.codigo} · ` : ''}
                    {registro.tanque_lleno
                        ? 'Tanque full: anota lo que entró según el voucher, con el kilometraje.'
                        : `Se registraron ${galones(registro.galones)} el ${formatearFecha(registro.fecha)}. Anota lo que dice el voucher del grifo.`}
                </DialogDescription>
            </DialogHeader>

            <form
                id="registrar-despacho"
                onSubmit={enviar}
                className="flex flex-col gap-4 px-1"
            >
                {/* La foto primero: con el voucher a la vista, el resto se
                    copia de ahí. No se exige. */}
                <Field
                    label="Foto del voucher"
                    error={errors.foto_voucher}
                    ayuda={
                        registro.foto_voucher
                            ? 'Ya tiene una foto: sube otra solo si la quieres reemplazar.'
                            : 'Opcional. Si la tomas con el celular, queda con el combustible.'
                    }
                >
                    {() => (
                        <CampoArchivo
                            acepta="imagen"
                            archivos={
                                data.foto_voucher ? [data.foto_voucher] : []
                            }
                            onArchivos={(lista) =>
                                setData('foto_voucher', lista[0] ?? null)
                            }
                            progreso={progress?.percentage ?? null}
                            onPreparando={setPreparando}
                        />
                    )}
                </Field>
                {registro.foto_voucher && (
                    <a
                        href={registro.foto_voucher}
                        target="_blank"
                        rel="noreferrer"
                        className="text-xs text-primary underline-offset-2 hover:underline"
                    >
                        Ver la foto actual
                    </a>
                )}
                <div className="grid grid-cols-2 gap-4">
                    <Field
                        label="Galones cargados"
                        error={errors.galones_despachados}
                        required
                        ayuda={
                            diferencia !== 0
                                ? `${diferencia > 0 ? '+' : ''}${diferencia.toFixed(1)} gal contra lo registrado`
                                : undefined
                        }
                    >
                        {(id) => (
                            <Input
                                id={id}
                                type="number"
                                inputMode="decimal"
                                min="0"
                                step="0.01"
                                value={data.galones_despachados}
                                onChange={(evento) =>
                                    setData(
                                        'galones_despachados',
                                        evento.target.value,
                                    )
                                }
                            />
                        )}
                    </Field>
                    <Field
                        label="Precio por galón (S/)"
                        error={errors.precio_galon}
                        required
                        ayuda={
                            importe !== null
                                ? `Importe: ${soles(importe)}`
                                : undefined
                        }
                    >
                        {(id) => (
                            <Input
                                id={id}
                                type="number"
                                inputMode="decimal"
                                min="0"
                                step="0.001"
                                value={data.precio_galon}
                                onChange={(evento) =>
                                    setData('precio_galon', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                </div>
                <div className="grid grid-cols-2 gap-4">
                    <Field
                        label="Kilometraje"
                        error={errors.kilometraje}
                        required={registro.tanque_lleno}
                        ayuda={
                            ultimoKm !== null
                                ? `Último km de la unidad: ${km(ultimoKm.km)} el ${formatearFecha(ultimoKm.fecha)}.`
                                : 'El odómetro al cargar: sirve para el rendimiento y el mantenimiento.'
                        }
                    >
                        {(id) => (
                            <Input
                                id={id}
                                type="number"
                                inputMode="numeric"
                                min="0"
                                step="1"
                                value={data.kilometraje}
                                onChange={(evento) =>
                                    setData('kilometraje', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                    <Field
                        label="Fecha del voucher"
                        error={errors.despachado_el}
                        required
                    >
                        {(id) => (
                            <Input
                                id={id}
                                type="date"
                                value={data.despachado_el}
                                onChange={(evento) =>
                                    setData(
                                        'despachado_el',
                                        evento.target.value,
                                    )
                                }
                            />
                        )}
                    </Field>
                </div>
                {avisoKm && !errors.kilometraje && (
                    <p
                        role="alert"
                        className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200"
                    >
                        {avisoKm}
                    </p>
                )}
                {queda !== null && (
                    <p className="text-xs text-muted-foreground tabular-nums">
                        {queda >= 0
                            ? `Con este voucher quedan ${galones(Math.round(queda * 100) / 100)} del tope de ${galones(tramo?.previsto ?? 0)}.`
                            : `Con este voucher el tramo pasa su tope de ${galones(tramo?.previsto ?? 0)} por ${galones(Math.round(-queda * 100) / 100)}.`}
                    </p>
                )}
                {noCabe && (
                    <label className="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                        <Checkbox
                            checked={data.confirmar_capacidad}
                            onCheckedChange={(marcado) =>
                                setData('confirmar_capacidad', marcado === true)
                            }
                        />
                        Revisé el voucher: los galones están bien.
                    </label>
                )}
                {quedanDespues !== null && quedanDespues > 0 && (
                    <p className="text-xs text-muted-foreground">
                        {quedanDespues === 1
                            ? 'Queda 1 tanque full sin galones después de este.'
                            : `Quedan ${quedanDespues} tanques full sin galones después de este.`}
                    </p>
                )}
            </form>

            <DialogFooter>
                <Button
                    type="submit"
                    form="registrar-despacho"
                    disabled={processing || preparando}
                >
                    Guardar voucher
                </Button>
            </DialogFooter>
        </>
    );
}

/**
 * Solo el precio del voucher: los galones y el kilometraje quedan como
 * están, y el importe se recalcula.
 */
function FormPrecio({
    registro,
    onCerrar,
}: {
    registro: CombustibleDelTicket;
    onCerrar: () => void;
}) {
    const galonesCargados = registro.despacho?.galones ?? registro.galones;
    const { data, setData, put, processing, errors } = useForm({
        precio_galon: String(registro.despacho?.precio_galon ?? ''),
    });
    const importe =
        data.precio_galon !== ''
            ? galonesCargados * Number(data.precio_galon)
            : null;

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        put(abastecimiento.precio(registro.id).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <>
            <DialogHeader>
                <DialogTitle>
                    Precio · {registro.punto ?? 'Sin punto'}
                </DialogTitle>
                <DialogDescription>
                    Cargó {galones(galonesCargados)}. Corrige el precio por
                    galón del voucher; lo demás lo corrige el administrador.
                </DialogDescription>
            </DialogHeader>

            <form
                id="corregir-precio"
                onSubmit={enviar}
                className="flex flex-col gap-4 px-1"
            >
                <Field
                    label="Precio por galón (S/)"
                    error={errors.precio_galon}
                    required
                    ayuda={
                        importe !== null
                            ? `Importe: ${soles(importe)}`
                            : undefined
                    }
                >
                    {(id) => (
                        <Input
                            id={id}
                            type="number"
                            inputMode="decimal"
                            min="0"
                            step="0.001"
                            autoFocus
                            value={data.precio_galon}
                            onChange={(evento) =>
                                setData('precio_galon', evento.target.value)
                            }
                        />
                    )}
                </Field>
            </form>

            <DialogFooter>
                <Button
                    type="submit"
                    form="corregir-precio"
                    disabled={processing}
                >
                    Guardar precio
                </Button>
            </DialogFooter>
        </>
    );
}

/**
 * Corregir lo autorizado cuando se registró mal: el punto, los galones, la
 * fecha o el tramo. El ticket no cambia: si era de otro, se anula y se
 * registra en el correcto.
 */
function FormEditar({
    registro,
    puntos,
    onCerrar,
}: {
    registro: CombustibleDelTicket;
    puntos: PuntoRegistro[];
    onCerrar: () => void;
}) {
    const [fueraDeLista, setFueraDeLista] = useState(registro.fuera_de_lista);
    const { data, setData, put, processing, errors } = useForm({
        sentido: registro.sentido ?? 'ida',
        punto_abastecimiento_id: registro.punto_id,
        punto_libre: registro.fuera_de_lista ? (registro.punto ?? '') : '',
        fecha: registro.fecha,
        galones: String(registro.galones),
        precio_galon:
            registro.precio_autorizado !== null
                ? String(registro.precio_autorizado)
                : '',
        motivo_exceso: registro.motivo_exceso ?? '',
        observacion: registro.observacion ?? '',
    });

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        put(abastecimiento.update(registro.id).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <>
            <DialogHeader>
                <DialogTitle>
                    Editar {galones(registro.galones)} ·{' '}
                    {registro.punto ?? 'Sin punto'}
                </DialogTitle>
                <DialogDescription>
                    Corrige lo que se autorizó. Si pasa el tope del tramo, pide
                    el motivo como al registrar.
                </DialogDescription>
            </DialogHeader>

            <form
                id="editar-combustible"
                onSubmit={enviar}
                className="flex flex-col gap-4 overflow-y-auto px-1"
            >
                <div className="grid grid-cols-2 gap-4">
                    <Field label="Tramo" error={errors.sentido} required>
                        {() => (
                            <Select
                                value={data.sentido}
                                onValueChange={(valor) =>
                                    setData(
                                        'sentido',
                                        valor as 'ida' | 'regreso',
                                    )
                                }
                            >
                                <SelectTrigger className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="ida">Ida</SelectItem>
                                    <SelectItem value="regreso">
                                        Vuelta
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        )}
                    </Field>
                    <Field label="Fecha" error={errors.fecha} required>
                        {(id) => (
                            <Input
                                id={id}
                                type="date"
                                value={data.fecha}
                                onChange={(evento) =>
                                    setData('fecha', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                </div>

                <div className="grid grid-cols-2 gap-4">
                    <Field label="Punto" error={errors.punto_abastecimiento_id}>
                        {() => (
                            <Select
                                value={
                                    fueraDeLista
                                        ? OTRO_PUNTO
                                        : data.punto_abastecimiento_id
                                          ? String(data.punto_abastecimiento_id)
                                          : undefined
                                }
                                onValueChange={(valor) => {
                                    const otro = valor === OTRO_PUNTO;

                                    setFueraDeLista(otro);
                                    setData((anterior) => ({
                                        ...anterior,
                                        punto_abastecimiento_id: otro
                                            ? null
                                            : Number(valor),
                                        punto_libre: otro
                                            ? anterior.punto_libre
                                            : '',
                                    }));
                                }}
                            >
                                <SelectTrigger className="w-full">
                                    <SelectValue placeholder="Elegir…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {puntos.map((punto) => (
                                        <SelectItem
                                            key={punto.id}
                                            value={String(punto.id)}
                                        >
                                            {punto.nombre}
                                        </SelectItem>
                                    ))}
                                    <SelectItem value={OTRO_PUNTO}>
                                        Otro punto (fuera de la lista)…
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        )}
                    </Field>
                    <Field
                        label="Galones autorizados"
                        error={errors.galones}
                        required
                    >
                        {(id) => (
                            <Input
                                id={id}
                                type="number"
                                inputMode="decimal"
                                min="0"
                                step="0.1"
                                value={data.galones}
                                onChange={(evento) =>
                                    setData('galones', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                </div>

                <Field
                    label="Precio por galón autorizado (S/)"
                    error={errors.precio_galon}
                    required
                >
                    {(id) => (
                        <Input
                            id={id}
                            type="number"
                            inputMode="decimal"
                            min="0"
                            step="0.001"
                            value={data.precio_galon}
                            onChange={(evento) =>
                                setData('precio_galon', evento.target.value)
                            }
                        />
                    )}
                </Field>

                {fueraDeLista && (
                    <Field
                        label="¿Dónde cargó?"
                        error={errors.punto_libre}
                        required
                    >
                        {(id) => (
                            <Input
                                id={id}
                                placeholder="Ej.: Primax Camaná"
                                maxLength={80}
                                value={data.punto_libre}
                                onChange={(evento) =>
                                    setData('punto_libre', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                )}

                {(registro.motivo_exceso || errors.motivo_exceso) && (
                    <Field
                        label="¿Por qué pasa el tope?"
                        error={errors.motivo_exceso}
                        required
                    >
                        {(id) => (
                            <Textarea
                                id={id}
                                rows={2}
                                maxLength={500}
                                value={data.motivo_exceso}
                                onChange={(evento) =>
                                    setData(
                                        'motivo_exceso',
                                        evento.target.value,
                                    )
                                }
                            />
                        )}
                    </Field>
                )}

                <Field label="Observación" error={errors.observacion}>
                    {(id) => (
                        <Textarea
                            id={id}
                            rows={2}
                            maxLength={500}
                            value={data.observacion}
                            onChange={(evento) =>
                                setData('observacion', evento.target.value)
                            }
                        />
                    )}
                </Field>
            </form>

            <DialogFooter>
                <Button
                    type="submit"
                    form="editar-combustible"
                    disabled={processing}
                >
                    Guardar cambios
                </Button>
            </DialogFooter>
        </>
    );
}

/** Anular no borra: el registro queda tachado, con quién y por qué. */
function FormAnular({
    registro,
    onCerrar,
}: {
    registro: CombustibleDelTicket;
    onCerrar: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({ motivo: '' });

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(abastecimiento.anular(registro.id).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <>
            <DialogHeader>
                <DialogTitle>
                    Anular {galones(registro.galones)} ·{' '}
                    {registro.punto ?? 'Sin punto'}
                </DialogTitle>
                <DialogDescription>
                    No se borra: queda tachado en el ticket, con tu nombre y el
                    motivo, y deja de contar.
                </DialogDescription>
            </DialogHeader>

            <form
                id="anular-combustible"
                onSubmit={enviar}
                className="flex flex-col gap-4 px-1"
            >
                <Field label="Motivo" error={errors.motivo} required>
                    {(id) => (
                        <Textarea
                            id={id}
                            rows={2}
                            maxLength={500}
                            autoFocus
                            value={data.motivo}
                            placeholder="Ej.: se registró dos veces"
                            onChange={(evento) =>
                                setData('motivo', evento.target.value)
                            }
                        />
                    )}
                </Field>
            </form>

            <DialogFooter>
                <Button
                    type="submit"
                    form="anular-combustible"
                    variant="destructive"
                    disabled={processing}
                >
                    Anular
                </Button>
            </DialogFooter>
        </>
    );
}
