import { Head, Link, router } from '@inertiajs/react';
import { ClipboardCheck, ReceiptText } from 'lucide-react';
import comprasGastos from '@/actions/App/Http/Controllers/ComprasYGastosController';
import { EncabezadoPantalla } from '@/components/encabezado-pantalla';
import { Button } from '@/components/ui/button';
import { StatusBadge } from '@/components/ui/status-badge';
import { TablaDatos, Truncado } from '@/components/ui/tabla-datos';
import { formatearFecha } from '@/lib/format';
import { index as aprobaciones } from '@/routes/aprobaciones';

/** Un pedido de compra o un vale de gasto que espera a gerencia. */
type Pendiente = {
    clave: string;
    tipo: 'compra' | 'gasto';
    tipo_label: string;
    numero: string;
    titulo: string;
    detalle: string | null;
    monto: string;
    pidio: string | null;
    fecha: string | null;
    urgente: boolean;
    url: string;
};

type Props = {
    porAprobar: Pendiente[];
    porPagar: Pendiente[];
};

/**
 * La bandeja de gerencia: lo que espera su aprobación y lo aprobado que
 * falta pagar, sea compra o vale de gasto. Cada fila abre su ficha, que es
 * donde se decide.
 */
export default function Aprobaciones({ porAprobar, porPagar }: Props) {
    const bandeja = (
        titulo: string,
        filas: Pendiente[],
        vacio: string,
        accion: string,
    ) => (
        <section className="flex flex-col gap-2">
            <h2 className="flex items-center gap-2 text-sm font-semibold">
                {titulo}
                <span className="rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground tabular-nums">
                    {filas.length}
                </span>
            </h2>
            <TablaDatos
                filas={filas}
                clave={(fila) => fila.clave}
                vacio={vacio}
                onFila={(fila) => router.visit(fila.url)}
                tarjeta={(fila) => (
                    <Link
                        href={fila.url}
                        className="flex flex-col gap-2 rounded-xl border bg-card p-4"
                    >
                        <span className="flex items-start justify-between gap-2">
                            <span className="flex flex-col">
                                <span className="font-mono text-xs text-muted-foreground">
                                    {fila.numero} · {fila.tipo_label}
                                </span>
                                <span className="font-medium">
                                    {fila.titulo}
                                </span>
                            </span>
                            <span className="text-base font-semibold whitespace-nowrap tabular-nums">
                                {fila.monto}
                            </span>
                        </span>
                        {fila.detalle && (
                            <span className="line-clamp-2 text-sm text-muted-foreground">
                                {fila.detalle}
                            </span>
                        )}
                        <span className="text-xs text-muted-foreground">
                            {fila.pidio && `Pidió ${fila.pidio}`}
                            {fila.pidio && fila.fecha && ' · '}
                            {fila.fecha && formatearFecha(fila.fecha)}
                        </span>
                    </Link>
                )}
                columnas={[
                    {
                        clave: 'numero',
                        titulo: 'Documento',
                        ancho: 'w-44',
                        celda: (fila) => (
                            <>
                                <span className="font-mono text-xs">
                                    {fila.numero}
                                </span>
                                <span className="mt-0.5 flex items-center gap-1.5 text-xs text-muted-foreground">
                                    {fila.tipo_label}
                                    {fila.urgente && (
                                        <StatusBadge
                                            label={
                                                titulo === 'Por pagar'
                                                    ? 'Vencido'
                                                    : 'Emergencia'
                                            }
                                            tone="danger"
                                            dot={false}
                                        />
                                    )}
                                </span>
                            </>
                        ),
                    },
                    {
                        clave: 'titulo',
                        titulo: 'Qué es',
                        className: 'text-sm',
                        celda: (fila) => (
                            <>
                                <Truncado className="font-medium">
                                    {fila.titulo}
                                </Truncado>
                                {fila.detalle && (
                                    <Truncado className="text-xs text-muted-foreground">
                                        {fila.detalle}
                                    </Truncado>
                                )}
                            </>
                        ),
                    },
                    {
                        clave: 'pidio',
                        titulo: 'Pidió',
                        ancho: 'w-[18%]',
                        className: 'text-sm',
                        celda: (fila) => fila.pidio ?? '—',
                    },
                    {
                        clave: 'fecha',
                        titulo: titulo === 'Por pagar' ? 'Vence' : 'Pedido el',
                        ancho: 'w-28',
                        celda: (fila) =>
                            fila.fecha ? formatearFecha(fila.fecha) : '—',
                    },
                    {
                        clave: 'monto',
                        titulo: 'Monto',
                        ancho: 'w-36',
                        alinear: 'derecha',
                        className: 'text-sm font-semibold tabular-nums',
                        celda: (fila) => fila.monto,
                    },
                    {
                        clave: 'accion',
                        ancho: 'w-32',
                        alinear: 'derecha',
                        conAcciones: true,
                        celda: (fila) => (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={fila.url}>{accion}</Link>
                            </Button>
                        ),
                    },
                ]}
            />
        </section>
    );

    return (
        <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-4 md:p-6">
            <Head title="Por aprobar y pagar" />

            <EncabezadoPantalla
                titulo="Por aprobar y pagar"
                descripcion="Los pedidos de compra y los vales de gasto que esperan a gerencia, y lo aprobado que falta pagar."
                icono={ClipboardCheck}
                acciones={
                    // Lo ya resuelto no está acá: queda en el registro.
                    <Button variant="outline" asChild>
                        <Link href={comprasGastos.index()}>
                            <ReceiptText />
                            Ver todo lo pedido
                        </Link>
                    </Button>
                }
            />

            {bandeja(
                'Por aprobar',
                porAprobar,
                'Nada espera tu aprobación.',
                'Revisar',
            )}
            {bandeja(
                'Por pagar',
                porPagar,
                'No hay nada aprobado pendiente de pago.',
                'Anotar pago',
            )}
        </div>
    );
}

Aprobaciones.layout = {
    breadcrumbs: [{ title: 'Por aprobar y pagar', href: aprobaciones().url }],
};
