import { router, useForm, usePage } from '@inertiajs/react';
import { Fuel, Plus, Trash2, Undo2 } from 'lucide-react';
import { useState } from 'react';
import adicionales from '@/actions/App/Http/Controllers/AdicionalTramoController';
import retornosVacios from '@/actions/App/Http/Controllers/RetornoVacioController';
import { Button } from '@/components/ui/button';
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
import {
    ChipRetornoVacio,
    FONDO_RETORNO_VACIO,
} from '@/components/viajes/chip-retorno-vacio';
import { formatearFecha } from '@/lib/format';
import { cn } from '@/lib/utils';
import type {
    OpcionRetornoVacio,
    OpcionesVuelta,
    RetornoVacioDelTicket,
    Sentido,
    Vuelta,
} from '@/types/vueltas';

const NOMBRE_TRAMO: Record<Sentido, string> = { ida: 'Ida', regreso: 'Vuelta' };

/**
 * Lo que se le suma a un tramo del ticket después de programado, con su
 * motivo: una ruta de la tabla (la carga posterior: descarga en Moquegua y
 * carga harina en Ilo) o galones sueltos para un desvío que no está en la
 * tabla (descargar en Lurín antes de subir). Suben el tope del tramo como
 * una ruta más, aunque el tramo ya tenga combustible autorizado.
 *
 * Acá también se marca el retorno vacío que se cobra («Regresa vacía»): va
 * en morado, con la GR de la que cuelga el cobro.
 */
export function AdicionalesVuelta({ vuelta }: { vuelta: Vuelta }) {
    const [agregando, setAgregando] = useState(false);
    const [regresaVacia, setRegresaVacia] = useState(false);
    const opcionesRetorno = vuelta.opciones_retorno_vacio ?? [];

    if (vuelta.adicionales.length === 0 && !vuelta.editable) {
        return null;
    }

    const quitar = (id: number) =>
        router.delete(adicionales.destroy([vuelta.id, id]).url, {
            preserveScroll: true,
        });

    return (
        <section className="flex flex-col gap-2">
            <div className="flex items-center justify-between gap-2">
                <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                    Carga posterior y adicionales
                </h3>
                {vuelta.editable && (
                    <div className="flex flex-wrap justify-end gap-2">
                        {opcionesRetorno.length > 0 && (
                            <Button
                                size="sm"
                                variant="outline"
                                className="border-violet-300 text-violet-800 hover:bg-violet-50 hover:text-violet-900 dark:border-violet-800 dark:text-violet-300 dark:hover:bg-violet-950/50"
                                onClick={() => setRegresaVacia(true)}
                            >
                                <Undo2 className="size-3.5" />
                                Regresa vacía
                            </Button>
                        )}
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setAgregando(true)}
                        >
                            <Plus className="size-3.5" />
                            Sumar al tramo
                        </Button>
                    </div>
                )}
            </div>
            {vuelta.adicionales.length === 0 ? (
                <p className="text-xs text-muted-foreground">
                    Si la unidad carga algo más en el camino o se desvía: suma
                    una ruta de la tabla o galones sueltos, con su motivo. Si la
                    liberan sin carga y ese regreso se cobra: «Regresa vacía».
                </p>
            ) : (
                <ul className="flex flex-col divide-y rounded-lg border">
                    {vuelta.adicionales.map((adicional) => (
                        <li
                            key={adicional.id}
                            className={cn(
                                'flex items-start justify-between gap-2 p-2 text-sm',
                                adicional.retorno_vacio &&
                                    cn(
                                        FONDO_RETORNO_VACIO,
                                        'first:rounded-t-lg last:rounded-b-lg',
                                    ),
                            )}
                        >
                            <span className="flex flex-col gap-0.5">
                                {adicional.retorno_vacio && (
                                    <SituacionRetorno
                                        retorno={adicional.retorno_vacio}
                                    />
                                )}
                                <span>
                                    <Fuel className="mr-1 inline size-3.5" />
                                    <span className="font-medium tabular-nums">
                                        +{adicional.galones} gal
                                    </span>{' '}
                                    <span
                                        className={cn(
                                            'text-xs font-medium',
                                            adicional.sentido === 'ida'
                                                ? 'text-amber-700 dark:text-amber-400'
                                                : 'text-violet-700 dark:text-violet-400',
                                        )}
                                    >
                                        {NOMBRE_TRAMO[adicional.sentido]}
                                    </span>
                                </span>
                                {adicional.ruta && (
                                    <span className="text-xs font-medium">
                                        {adicional.ruta}
                                        {adicional.viaticos > 0 &&
                                            ` · viáticos S/ ${adicional.viaticos}`}
                                    </span>
                                )}
                                <span className="text-xs">
                                    {adicional.motivo}
                                </span>
                                <span className="text-[11px] text-muted-foreground">
                                    {formatearFecha(adicional.fecha)}
                                    {adicional.por && ` · ${adicional.por}`}
                                </span>
                            </span>
                            {adicional.quitable && (
                                <Button
                                    size="icon"
                                    variant="ghost"
                                    aria-label={
                                        adicional.retorno_vacio
                                            ? 'Quitar retorno vacío'
                                            : 'Quitar adicional'
                                    }
                                    title="Quitar (el tramo todavía no tiene combustible)"
                                    onClick={() => quitar(adicional.id)}
                                >
                                    <Trash2 className="size-3.5" />
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {agregando && (
                <AdicionalDialog
                    vueltaId={vuelta.id}
                    sentidoInicial={
                        vuelta.regreso.length > 0 ? 'regreso' : 'ida'
                    }
                    onCerrar={() => setAgregando(false)}
                />
            )}
            {regresaVacia && (
                <RegresaVaciaDialog
                    vueltaId={vuelta.id}
                    opciones={opcionesRetorno}
                    onCerrar={() => setRegresaVacia(false)}
                />
            )}
        </section>
    );
}

/** En qué va el cobro del retorno vacío: esperando su GR, colgado o facturado. */
function SituacionRetorno({ retorno }: { retorno: RetornoVacioDelTicket }) {
    return (
        <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
            <ChipRetornoVacio trayecto={retorno.trayecto} />
            <span className="text-xs font-medium text-violet-800 dark:text-violet-300">
                {retorno.guia === null ? (
                    'Esperando su guía'
                ) : (
                    <>
                        Se cobra con la GR{' '}
                        <span className="font-mono">{retorno.guia}</span>
                    </>
                )}
                {retorno.factura && (
                    <>
                        {' · '}factura{' '}
                        <span className="font-mono">{retorno.factura}</span>
                    </>
                )}
            </span>
        </span>
    );
}

function hoy(): string {
    const fecha = new Date();
    const dos = (n: number) => String(n).padStart(2, '0');

    return `${fecha.getFullYear()}-${dos(fecha.getMonth() + 1)}-${dos(fecha.getDate())}`;
}

/**
 * Marca que la unidad regresa sin carga y que ese regreso se cobra: suma el
 * combustible del trayecto al ticket y deja el cobro esperando la próxima
 * guía de la unidad, que es la carga que fue a buscar.
 */
function RegresaVaciaDialog({
    vueltaId,
    opciones,
    onCerrar,
}: {
    vueltaId: number;
    opciones: OpcionRetornoVacio[];
    onCerrar: () => void;
}) {
    const { data, setData, post, processing, errors } = useForm({
        ruta_id: opciones.length === 1 ? opciones[0].value : '',
        fecha: hoy(),
        nota: '',
    });
    const elegida = opciones.find((opcion) => opcion.value === data.ruta_id);

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(retornosVacios.store(vueltaId).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="md:max-w-md">
                <DialogHeader>
                    <DialogTitle>Regresa vacía</DialogTitle>
                    <DialogDescription>
                        Para el regreso sin carga que se cobra. Suma su
                        combustible al ticket y el cobro queda colgado de la
                        próxima guía de la unidad.
                    </DialogDescription>
                </DialogHeader>
                <form
                    id="regresa-vacia"
                    onSubmit={enviar}
                    className="flex flex-col gap-4 px-1"
                >
                    <Field
                        label="Trayecto"
                        error={errors.ruta_id}
                        required
                        ayuda={elegida?.descripcion || undefined}
                    >
                        {() => (
                            <Select
                                value={data.ruta_id || undefined}
                                onValueChange={(valor) =>
                                    setData('ruta_id', valor)
                                }
                            >
                                <SelectTrigger className="w-full">
                                    <SelectValue placeholder="¿De dónde a dónde regresa vacía?" />
                                </SelectTrigger>
                                <SelectContent>
                                    {opciones.map((opcion) => (
                                        <SelectItem
                                            key={opcion.value}
                                            value={opcion.value}
                                        >
                                            {opcion.label}
                                            {opcion.galones !== null &&
                                                ` · ${opcion.galones} gal`}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                    </Field>
                    <Field
                        label="La liberaron el"
                        error={errors.fecha}
                        required
                    >
                        {(id) => (
                            <Input
                                id={id}
                                type="date"
                                max={hoy()}
                                value={data.fecha}
                                onChange={(evento) =>
                                    setData('fecha', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                    <Field label="Nota" error={errors.nota}>
                        {(id) => (
                            <Textarea
                                id={id}
                                rows={2}
                                maxLength={180}
                                placeholder="Ej.: la mina está saturada de metal"
                                value={data.nota}
                                onChange={(evento) =>
                                    setData('nota', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                </form>
                <DialogFooter>
                    <Button
                        type="submit"
                        form="regresa-vacia"
                        disabled={
                            processing ||
                            data.ruta_id === '' ||
                            data.fecha === ''
                        }
                    >
                        Anotar retorno vacío
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * También se abre desde la bandeja de GR, al asignar una carga que no
 * estaba programada: ahí llega con el tramo y el motivo ya puestos.
 */
export function AdicionalDialog({
    vueltaId,
    sentidoInicial,
    motivoInicial = '',
    titulo = 'Sumar al tramo',
    descripcion,
    textoCerrar,
    onCerrar,
}: {
    vueltaId: number;
    /** La vuelta si ya está programada; si no, la ida. */
    sentidoInicial: Sentido;
    motivoInicial?: string;
    titulo?: string;
    descripcion?: string;
    /** Con texto, muestra el botón para cerrar sin sumar nada. */
    textoCerrar?: string;
    onCerrar: () => void;
}) {
    // Las rutas de la tabla llegan con la página (las mismas del formulario
    // de programar); sin ellas solo quedan los galones sueltos.
    const { tramos } = usePage<{ tramos?: OpcionesVuelta['tramos'] }>().props;
    const [tipo, setTipo] = useState<'ruta' | 'libre'>(
        tramos ? 'ruta' : 'libre',
    );

    const { data, setData, transform, post, processing, errors } = useForm<{
        sentido: Sentido;
        ruta_id: string;
        variante_ruta_id: string;
        galones: string;
        motivo: string;
    }>({
        sentido: sentidoInicial,
        ruta_id: '',
        variante_ruta_id: '',
        galones: '',
        motivo: motivoInicial,
    });

    // Lo que se suma en el camino casi siempre es un complemento (Camaná,
    // Ilo, Huaral): van primero, antes de las rutas principales.
    const rutas = [...(tramos?.[data.sentido] ?? [])].sort(
        (una, otra) => Number(otra.es_complemento) - Number(una.es_complemento),
    );
    const elegida = rutas.find((ruta) => ruta.value === data.ruta_id);
    const errores = errors as Record<string, string | undefined>;

    // Viaja solo lo del tipo elegido: una ruta de la tabla o galones.
    transform((datos) =>
        tipo === 'ruta'
            ? {
                  sentido: datos.sentido,
                  ruta_id: datos.ruta_id,
                  variante_ruta_id: datos.variante_ruta_id || null,
                  motivo: datos.motivo,
              }
            : {
                  sentido: datos.sentido,
                  galones: datos.galones,
                  motivo: datos.motivo,
              },
    );

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(adicionales.store(vueltaId).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    const incompleto =
        data.motivo.trim() === '' ||
        (tipo === 'ruta' ? data.ruta_id === '' : data.galones === '');

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="md:max-w-md">
                <DialogHeader>
                    <DialogTitle>{titulo}</DialogTitle>
                    <DialogDescription>
                        {descripcion ??
                            'Para la carga que sale en el camino o un desvío. Sube el tope del tramo, aunque ya tenga combustible autorizado.'}
                    </DialogDescription>
                </DialogHeader>
                <form
                    id="agregar-adicional"
                    onSubmit={enviar}
                    className="flex flex-col gap-4 px-1"
                >
                    {tramos && (
                        <div className="grid grid-cols-2 gap-2">
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    tipo === 'ruta' ? 'default' : 'outline'
                                }
                                onClick={() => setTipo('ruta')}
                            >
                                Ruta de la tabla
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    tipo === 'libre' ? 'default' : 'outline'
                                }
                                onClick={() => setTipo('libre')}
                            >
                                Galones sueltos
                            </Button>
                        </div>
                    )}
                    <div className="grid grid-cols-2 gap-4">
                        <Field label="Tramo" error={errors.sentido} required>
                            {() => (
                                <Select
                                    value={data.sentido}
                                    onValueChange={(valor) =>
                                        setData((anterior) => ({
                                            ...anterior,
                                            sentido: valor as Sentido,
                                            ruta_id: '',
                                            variante_ruta_id: '',
                                        }))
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
                        {tipo === 'libre' && (
                            <Field
                                label="Galones"
                                error={errors.galones}
                                required
                            >
                                {(id) => (
                                    <Input
                                        id={id}
                                        type="number"
                                        inputMode="decimal"
                                        min="1"
                                        step="1"
                                        autoFocus
                                        value={data.galones}
                                        onChange={(evento) =>
                                            setData(
                                                'galones',
                                                evento.target.value,
                                            )
                                        }
                                    />
                                )}
                            </Field>
                        )}
                    </div>
                    {tipo === 'ruta' && (
                        <Field
                            label="Ruta"
                            error={errores.ruta_id}
                            required
                            ayuda={elegida?.dotacion || undefined}
                        >
                            {() => (
                                <Select
                                    value={data.ruta_id || undefined}
                                    onValueChange={(valor) =>
                                        setData((anterior) => ({
                                            ...anterior,
                                            ruta_id: valor,
                                            variante_ruta_id: '',
                                        }))
                                    }
                                >
                                    <SelectTrigger className="w-full">
                                        <SelectValue placeholder="Elige la ruta que se suma" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {rutas.map((ruta) => (
                                            <SelectItem
                                                key={ruta.value}
                                                value={ruta.value}
                                            >
                                                {ruta.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        </Field>
                    )}
                    {tipo === 'ruta' &&
                        elegida &&
                        elegida.variantes.length > 0 && (
                            <Field
                                label="Variante (según el peso)"
                                error={errores.variante_ruta_id}
                                ayuda="Si todavía no se sabe, se elige después en Abastecimiento."
                            >
                                {() => (
                                    <Select
                                        value={
                                            data.variante_ruta_id || undefined
                                        }
                                        onValueChange={(valor) =>
                                            setData('variante_ruta_id', valor)
                                        }
                                    >
                                        <SelectTrigger className="w-full">
                                            <SelectValue placeholder="Por definir" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {elegida.variantes.map(
                                                (variante) => (
                                                    <SelectItem
                                                        key={variante.id}
                                                        value={String(
                                                            variante.id,
                                                        )}
                                                    >
                                                        {variante.nombre}
                                                    </SelectItem>
                                                ),
                                            )}
                                        </SelectContent>
                                    </Select>
                                )}
                            </Field>
                        )}
                    <Field label="Motivo" error={errors.motivo} required>
                        {(id) => (
                            <Textarea
                                id={id}
                                rows={2}
                                maxLength={180}
                                placeholder={
                                    tipo === 'ruta'
                                        ? 'Ej.: descargó en Moquegua y carga harina en Ilo'
                                        : 'Ej.: descarga en Lurín antes de subir'
                                }
                                value={data.motivo}
                                onChange={(evento) =>
                                    setData('motivo', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                </form>
                <DialogFooter>
                    {textoCerrar && (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onCerrar}
                        >
                            {textoCerrar}
                        </Button>
                    )}
                    <Button
                        type="submit"
                        form="agregar-adicional"
                        disabled={processing || incompleto}
                    >
                        Agregar
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
