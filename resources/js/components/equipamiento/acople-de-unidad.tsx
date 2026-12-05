import { Link, useForm } from '@inertiajs/react';
import { Link2, Truck, UserRound } from 'lucide-react';
import { useState } from 'react';
import { store as acoplarRuta } from '@/actions/App/Http/Controllers/AcopleController';
import equipamiento from '@/actions/App/Http/Controllers/EquipamientoCarretaController';
import InputError from '@/components/input-error';
import { SelectorBuscable } from '@/components/selector-buscable';
import { Aviso } from '@/components/ui/aviso';
import { Button } from '@/components/ui/button';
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
import { formatearFecha, formatearPlaca } from '@/lib/format';
import type { AcopleDeUnidad, OpcionesDeAcople } from '@/types/equipamiento';

type Props = {
    unidad: { id: number; placa: string; tipo: 'tracto' | 'carreta' };
    /** El que rige hoy; null si la unidad no está acoplada. */
    acople: AcopleDeUnidad | null;
    /** Del más reciente al más antiguo, con el vigente incluido. */
    historial: AcopleDeUnidad[];
    /** Null: no es un tracto o quien mira no puede acoplar. */
    opciones: OpcionesDeAcople | null;
    hoy: string;
};

/**
 * La unidad como conjunto: con qué carreta y qué conductor anda el tracto,
 * desde cuándo, y con cuáles anduvo antes. Se acopla y se cambia desde la
 * ficha del tracto; la carreta solo muestra quién la jala.
 */
export function AcopleDeUnidadCard({
    unidad,
    acople,
    historial,
    opciones,
    hoy,
}: Props) {
    const [editando, setEditando] = useState(false);
    const anteriores = historial.filter((fila) => fila.hasta !== null);
    const esTracto = unidad.tipo === 'tracto';

    return (
        <section className="flex flex-col gap-3 rounded-xl border bg-card p-4">
            <div className="flex items-start justify-between gap-3">
                <div className="flex min-w-0 flex-col gap-2 text-sm">
                    <h2 className="flex items-center gap-2 font-semibold">
                        <Link2 className="size-4 text-muted-foreground" />
                        Unidad
                    </h2>

                    {acople === null ? (
                        <p className="text-muted-foreground">
                            {esTracto
                                ? 'Todavía no se dijo con qué carreta y qué conductor anda.'
                                : 'Suelta: hoy no la jala ningún tracto.'}
                        </p>
                    ) : (
                        <dl className="grid gap-1.5">
                            <div className="flex items-center gap-2">
                                <Truck className="size-4 shrink-0 text-muted-foreground" />
                                <dt className="sr-only">
                                    {esTracto ? 'Carreta' : 'Tracto'}
                                </dt>
                                <dd>
                                    <Pareja
                                        esTracto={esTracto}
                                        acople={acople}
                                    />
                                </dd>
                            </div>
                            <div className="flex items-center gap-2">
                                <UserRound className="size-4 shrink-0 text-muted-foreground" />
                                <dt className="sr-only">Conductor</dt>
                                <dd>
                                    {acople.conductor?.nombre ?? (
                                        <span className="text-muted-foreground">
                                            Sin conductor
                                        </span>
                                    )}
                                </dd>
                            </div>
                            <p className="text-xs text-muted-foreground">
                                Desde el {formatearFecha(acople.desde)}
                                {acople.nota && ` · ${acople.nota}`}
                            </p>
                        </dl>
                    )}
                </div>

                {opciones && (
                    <Button
                        variant={acople === null ? 'default' : 'outline'}
                        size="sm"
                        onClick={() => setEditando(true)}
                    >
                        {acople === null ? 'Acoplar' : 'Cambiar'}
                    </Button>
                )}
            </div>

            {anteriores.length > 0 && (
                <details className="text-sm">
                    <summary className="cursor-pointer text-xs font-medium text-muted-foreground">
                        Antes anduvo con ({anteriores.length})
                    </summary>
                    <ul className="mt-2 flex flex-col divide-y">
                        {anteriores.map((fila) => (
                            <li
                                key={fila.id}
                                className="flex flex-col gap-0.5 py-2"
                            >
                                <span>
                                    {esTracto
                                        ? fila.carreta
                                            ? formatearPlaca(fila.carreta.placa)
                                            : 'Sin carreta'
                                        : formatearPlaca(fila.tracto.placa)}
                                    {' · '}
                                    {fila.conductor?.nombre ?? 'sin conductor'}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {formatearFecha(fila.desde)} al{' '}
                                    {formatearFecha(fila.hasta)}
                                    {fila.nota && ` · ${fila.nota}`}
                                </span>
                            </li>
                        ))}
                    </ul>
                </details>
            )}

            {editando && opciones && (
                <AcoplarDialog
                    unidad={unidad}
                    acople={acople}
                    opciones={opciones}
                    hoy={hoy}
                    onCerrar={() => setEditando(false)}
                />
            )}
        </section>
    );
}

/** La otra mitad del conjunto, con enlace a su ficha. */
function Pareja({
    esTracto,
    acople,
}: {
    esTracto: boolean;
    acople: AcopleDeUnidad;
}) {
    const pareja = esTracto ? acople.carreta : acople.tracto;

    if (pareja === null) {
        return <span className="text-muted-foreground">Sin carreta</span>;
    }

    return (
        <Link
            href={equipamiento.show(pareja.id)}
            className="font-medium tracking-wide underline-offset-4 hover:underline"
        >
            {esTracto ? 'Carreta' : 'Tracto'} {formatearPlaca(pareja.placa)}
        </Link>
    );
}

/** El 0 es «ninguno»: el selector no admite quedar vacío. */
const NINGUNO = 0;

function AcoplarDialog({
    unidad,
    acople,
    opciones,
    hoy,
    onCerrar,
}: {
    unidad: Props['unidad'];
    acople: AcopleDeUnidad | null;
    opciones: OpcionesDeAcople;
    hoy: string;
    onCerrar: () => void;
}) {
    const placa = formatearPlaca(unidad.placa);
    const { data, setData, post, transform, processing, errors } = useForm({
        carreta_id:
            acople?.carreta?.id ?? opciones.propuesta?.carreta_id ?? NINGUNO,
        conductor_id:
            acople?.conductor?.id ??
            opciones.propuesta?.conductor_id ??
            NINGUNO,
        desde: hoy,
        nota: '',
    });

    const carreta = opciones.carretas.find((c) => c.id === data.carreta_id);
    const conductor = opciones.conductores.find(
        (c) => c.id === data.conductor_id,
    );
    // De qué otras unidades saldrían al guardar.
    const salenDe = [
        carreta?.con && carreta.con !== unidad.placa
            ? `la carreta sale de ${formatearPlaca(carreta.con)}`
            : null,
        conductor?.con && conductor.con !== unidad.placa
            ? `${conductor.nombre} sale de ${formatearPlaca(conductor.con)}`
            : null,
    ].filter((texto) => texto !== null);

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();
        evento.stopPropagation();

        transform((datos) => ({
            carreta_id: datos.carreta_id || null,
            conductor_id: datos.conductor_id || null,
            desde: datos.desde,
            nota: datos.nota || null,
        }));
        post(acoplarRuta(unidad.id).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={guardar} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {acople === null
                                ? `Acoplar ${placa}`
                                : `Cambiar la unidad ${placa}`}
                        </DialogTitle>
                        <DialogDescription>
                            {acople === null
                                ? opciones.propuesta?.carreta_id ||
                                  opciones.propuesta?.conductor_id
                                    ? 'Propuesto según su último ticket: confirma o corrige.'
                                    : 'Con qué carreta y qué conductor anda.'
                                : 'Lo de hoy queda en el historial con su fecha.'}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-1.5">
                        <Label htmlFor="acople-carreta">Carreta</Label>
                        <SelectorBuscable
                            id="acople-carreta"
                            etiqueta="Carreta"
                            valor={data.carreta_id}
                            onCambio={(valor) => setData('carreta_id', valor)}
                            invalido={Boolean(errors.carreta_id)}
                            opciones={[
                                { valor: NINGUNO, etiqueta: 'Sin carreta' },
                                ...opciones.carretas.map((c) => ({
                                    valor: c.id,
                                    etiqueta:
                                        formatearPlaca(c.placa) +
                                        (c.con && c.con !== unidad.placa
                                            ? ` · hoy con ${formatearPlaca(c.con)}`
                                            : ''),
                                    detalle: c.placa,
                                })),
                            ]}
                        />
                        <InputError message={errors.carreta_id} />
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="acople-conductor">Conductor</Label>
                        <SelectorBuscable
                            id="acople-conductor"
                            etiqueta="Conductor"
                            valor={data.conductor_id}
                            onCambio={(valor) => setData('conductor_id', valor)}
                            invalido={Boolean(errors.conductor_id)}
                            opciones={[
                                { valor: NINGUNO, etiqueta: 'Sin conductor' },
                                ...opciones.conductores.map((c) => ({
                                    valor: c.id,
                                    etiqueta:
                                        c.nombre +
                                        (c.con && c.con !== unidad.placa
                                            ? ` · hoy en ${formatearPlaca(c.con)}`
                                            : ''),
                                })),
                            ]}
                        />
                        <InputError message={errors.conductor_id} />
                    </div>

                    {salenDe.length > 0 && (
                        <Aviso>
                            Al guardar, {salenDe.join(' y ')}. Queda anotado en
                            el historial de esa unidad.
                        </Aviso>
                    )}

                    <div className="grid gap-1.5">
                        <Label htmlFor="acople-desde">Desde el</Label>
                        <Input
                            id="acople-desde"
                            type="date"
                            max={hoy}
                            value={data.desde}
                            onChange={(e) => setData('desde', e.target.value)}
                            className="w-44"
                        />
                        <InputError message={errors.desde} />
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="acople-nota">Nota (opcional)</Label>
                        <Input
                            id="acople-nota"
                            maxLength={300}
                            placeholder="Por qué cambia: descanso, taller, reemplazo…"
                            value={data.nota}
                            onChange={(e) => setData('nota', e.target.value)}
                        />
                        <InputError message={errors.nota} />
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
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
