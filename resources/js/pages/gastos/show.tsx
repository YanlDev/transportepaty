import { Head, Link, setLayoutProps, useForm } from '@inertiajs/react';
import {
    Check,
    Download,
    HandCoins,
    Paperclip,
    Pencil,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import { show as fichaDeProveedor } from '@/actions/App/Http/Controllers/Almacen/ProveedorController';
import gastos, {
    anular,
    aprobar,
    rebajar,
    rechazar,
} from '@/actions/App/Http/Controllers/ValeGastoController';
import { AnularDialog } from '@/components/almacen/anular-dialog';
import { Dato } from '@/components/almacen/dato';
import { EncabezadoPantalla } from '@/components/encabezado-pantalla';
import { PagarValeDialog } from '@/components/gastos/pagar-vale-dialog';
import type { CorreccionDeVale } from '@/components/gastos/pedir-vale-dialog';
import { PedirValeDialog } from '@/components/gastos/pedir-vale-dialog';
import { PonerProveedorDialog } from '@/components/gastos/poner-proveedor-dialog';
import InputError from '@/components/input-error';
import {
    NotaDeRebaja,
    RebajaAcordadaDialog,
} from '@/components/rebaja-acordada';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { StatusBadge } from '@/components/ui/status-badge';
import {
    formatearFecha,
    formatearFechaHora,
    formatearSoles,
} from '@/lib/format';
import type { EnumOption } from '@/types/fleet';
import { TONO_VALE_GASTO } from '@/types/gastos';
import type { ValeGastoDetalle } from '@/types/gastos';

type Props = {
    vale: ValeGastoDetalle;
    puede: {
        aprobar: boolean;
        pagar: boolean;
        anular: boolean;
        ponerProveedor: boolean;
        verProveedor: boolean;
        corregir: boolean;
        rebajar: boolean;
    };
    /** Lo que necesita el formulario de corrección; null si no se corrige. */
    correccion: CorreccionDeVale | null;
    medios: EnumOption[];
    hoy: string;
    maximoKb: number;
};

/**
 * Un vale de gasto: quién pide, de qué área, cuánto y para qué, y lo que
 * gerencia decidió.
 */
export default function GastoShow({
    vale,
    puede,
    correccion,
    medios,
    hoy,
    maximoKb,
}: Props) {
    const [pagando, setPagando] = useState(false);
    const [corrigiendo, setCorrigiendo] = useState(false);
    const [poniendoRuc, setPoniendoRuc] = useState(false);
    setLayoutProps({
        breadcrumbs: [
            { title: 'Vales de gasto', href: gastos.index().url },
            { title: vale.numero, href: gastos.show(vale.id).url },
        ],
    });

    const aprobacion = useForm({});
    const erroresAprobacion = aprobacion.errors as Record<
        string,
        string | undefined
    >;

    return (
        <div className="mx-auto flex w-full max-w-4xl flex-col gap-4 p-4 md:p-6">
            <Head title={vale.numero} />

            <EncabezadoPantalla
                titulo={`Vale de gasto ${vale.numero}`}
                descripcion={`${vale.area} · ${vale.categoria}`}
                icono={HandCoins}
                acciones={
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge
                            label={vale.estado_label}
                            tone={TONO_VALE_GASTO[vale.estado]}
                        />
                        {vale.pdf && (
                            <Button variant="outline" asChild>
                                <a href={vale.pdf}>
                                    <Download className="size-4" />
                                    Hoja del vale
                                </a>
                            </Button>
                        )}
                        {correccion && (
                            <Button
                                variant="outline"
                                onClick={() => setCorrigiendo(true)}
                            >
                                <Pencil className="size-4" />
                                Corregir
                            </Button>
                        )}
                        {puede.rebajar && (
                            <RebajaAcordadaDialog
                                url={rebajar(vale.id).url}
                                numero={vale.numero}
                                actual={vale.monto}
                            />
                        )}
                        {puede.anular && (
                            <AnularDialog
                                url={anular(vale.id).url}
                                titulo={`Anular ${vale.numero}`}
                                descripcion="El vale queda a la vista con el motivo, pero ya no sirve para gastar."
                            />
                        )}
                    </div>
                }
            />

            {puede.aprobar && (
                <section className="flex flex-col gap-3 rounded-xl border border-amber-500/40 bg-amber-500/5 p-5">
                    <h2 className="text-sm font-semibold">
                        Espera tu aprobación
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {vale.area} pide{' '}
                        <strong className="text-foreground">
                            {formatearSoles(vale.monto)}
                        </strong>{' '}
                        para pagarle a {vale.beneficiario}. Al aprobarlo, quien
                        lo pidió recibe el aviso de que ya puede gastar.
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            disabled={aprobacion.processing}
                            onClick={() =>
                                aprobacion.post(aprobar(vale.id).url, {
                                    preserveScroll: true,
                                })
                            }
                        >
                            {aprobacion.processing ? (
                                <Spinner />
                            ) : (
                                <Check className="size-4" />
                            )}
                            Aprobar el vale
                        </Button>
                        <AnularDialog
                            url={rechazar(vale.id).url}
                            titulo={`Rechazar ${vale.numero}`}
                            descripcion="Quien lo pidió verá el motivo."
                            etiqueta="Rechazar"
                            ayuda="Por qué se rechaza"
                        />
                    </div>
                    <InputError message={erroresAprobacion.aprobacion} />
                </section>
            )}

            {puede.pagar && (
                <section className="flex flex-col gap-3 rounded-xl border border-sky-500/40 bg-sky-500/5 p-5">
                    <h2 className="text-sm font-semibold">
                        Aprobado: falta anotar el pago
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Cuando se le pague{' '}
                        <strong className="text-foreground">
                            {formatearSoles(vale.monto)}
                        </strong>{' '}
                        a {vale.beneficiario}, anótalo acá con su voucher: el
                        vale queda cerrado.
                    </p>
                    <div>
                        <Button onClick={() => setPagando(true)}>
                            <Wallet className="size-4" />
                            Anotar el pago
                        </Button>
                    </div>
                </section>
            )}

            {vale.pago && (
                <p className="rounded-xl border border-emerald-500/40 bg-emerald-500/5 p-4 text-sm">
                    <strong>Pagado</strong>
                    {vale.pago.fecha &&
                        ` el ${formatearFecha(vale.pago.fecha)}`}
                    {vale.pago.medio && ` por ${vale.pago.medio.toLowerCase()}`}
                    {vale.pago.numero_operacion &&
                        `, operación ${vale.pago.numero_operacion}`}
                    {vale.pago.por && `. Lo anotó ${vale.pago.por}`}.
                    {vale.pago.voucher && (
                        <>
                            {' '}
                            <a
                                href={vale.pago.voucher}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-1 text-primary underline-offset-4 hover:underline"
                            >
                                <Paperclip className="size-3.5" />
                                Ver el voucher
                            </a>
                        </>
                    )}
                </p>
            )}

            {vale.estado === 'rechazado' && (
                <p className="rounded-xl border border-destructive/40 bg-destructive/5 p-4 text-sm">
                    <strong>Rechazado</strong>
                    {vale.rechazado_por && ` por ${vale.rechazado_por}`}
                    {vale.rechazado_at &&
                        ` el ${formatearFechaHora(vale.rechazado_at)}`}
                    : {vale.motivo_rechazo}
                </p>
            )}

            {vale.estado === 'anulado' && (
                <p className="rounded-xl border bg-muted/40 p-4 text-sm">
                    <strong>Anulado</strong>
                    {vale.anulado_por && ` por ${vale.anulado_por}`}
                    {vale.anulado_at &&
                        ` el ${formatearFechaHora(vale.anulado_at)}`}
                    : {vale.motivo_anulacion}
                </p>
            )}

            <section className="rounded-xl border bg-card p-5">
                <dl className="grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                    <Dato titulo="Monto">
                        <span className="text-base font-semibold tabular-nums">
                            {formatearSoles(vale.monto)}
                        </span>
                        {vale.rebaja && <NotaDeRebaja rebaja={vale.rebaja} />}
                    </Dato>
                    <Dato titulo="Se le paga a">
                        {vale.beneficiario}
                        {vale.proveedor && (
                            <span className="block text-xs text-muted-foreground">
                                {vale.proveedor.ruc &&
                                    `RUC ${vale.proveedor.ruc} · `}
                                {puede.verProveedor ? (
                                    <Link
                                        href={
                                            fichaDeProveedor(vale.proveedor.id)
                                                .url
                                        }
                                        className="text-primary underline-offset-4 hover:underline"
                                    >
                                        {vale.proveedor.nombre}
                                    </Link>
                                ) : (
                                    vale.proveedor.nombre
                                )}
                            </span>
                        )}
                        {puede.ponerProveedor && (
                            <button
                                type="button"
                                onClick={() => setPoniendoRuc(true)}
                                className="block text-xs text-primary underline-offset-4 hover:underline"
                            >
                                {vale.proveedor
                                    ? 'Cambiar el RUC'
                                    : 'Poner el RUC de quien factura'}
                            </button>
                        )}
                    </Dato>
                    <Dato titulo="Para">
                        {vale.destinos.length === 0
                            ? 'Gasto general del área'
                            : vale.destinos.map((destino) => (
                                  <span key={destino} className="block">
                                      {destino}
                                  </span>
                              ))}
                    </Dato>
                    <Dato titulo="Área">{vale.area}</Dato>
                    <Dato titulo="Categoría">{vale.categoria}</Dato>
                    <Dato titulo="Pidió">
                        {vale.solicitado_por ?? '—'}
                        {vale.solicitado && (
                            <span className="block text-xs text-muted-foreground">
                                {formatearFechaHora(vale.solicitado)}
                            </span>
                        )}
                    </Dato>
                    <Dato titulo="Aprobó">
                        {vale.aprobado_por ?? '—'}
                        {vale.aprobado_at && (
                            <span className="block text-xs text-muted-foreground">
                                {formatearFechaHora(vale.aprobado_at)}
                            </span>
                        )}
                    </Dato>
                    <div className="sm:col-span-2 lg:col-span-3">
                        <Dato titulo="Qué se paga">{vale.concepto}</Dato>
                    </div>
                    <div className="sm:col-span-2 lg:col-span-3">
                        <Dato titulo="Para qué">{vale.motivo}</Dato>
                    </div>
                    {vale.sustento.length > 0 && (
                        <div className="sm:col-span-2 lg:col-span-3">
                            <Dato titulo="Sustento">
                                <ul className="flex flex-col gap-1">
                                    {vale.sustento.map((archivo) => (
                                        <li key={archivo.id}>
                                            <a
                                                href={archivo.url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1.5 text-primary underline-offset-4 hover:underline"
                                            >
                                                <Paperclip className="size-3.5" />
                                                {archivo.nombre}
                                            </a>
                                        </li>
                                    ))}
                                </ul>
                            </Dato>
                        </div>
                    )}
                </dl>
            </section>

            {puede.ponerProveedor && (
                <PonerProveedorDialog
                    open={poniendoRuc}
                    onOpenChange={setPoniendoRuc}
                    vale={vale}
                />
            )}

            {correccion && corrigiendo && (
                <PedirValeDialog
                    open
                    onOpenChange={setCorrigiendo}
                    areas={correccion.areas}
                    areaDelUsuario={correccion.valores.area}
                    categorias={correccion.categorias}
                    vehiculos={correccion.vehiculos}
                    conductores={correccion.conductores}
                    maximoKb={maximoKb}
                    correccion={{ ...correccion, valeId: vale.id }}
                />
            )}

            {puede.pagar && (
                <PagarValeDialog
                    open={pagando}
                    onOpenChange={setPagando}
                    vale={vale}
                    medios={medios}
                    hoy={hoy}
                    maximoKb={maximoKb}
                />
            )}
        </div>
    );
}
