import { Head, Link, router, setLayoutProps } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    Banknote,
    CircleCheck,
    FileText,
    ShoppingCart,
    Truck,
} from 'lucide-react';
import proveedores from '@/actions/App/Http/Controllers/Almacen/ProveedorController';
import { AlmacenNav, migasAlmacen } from '@/components/almacen/almacen-nav';
import { Dato } from '@/components/almacen/dato';
import { EstadoDocumento } from '@/components/almacen/estado-documento';
import { ProveedorDialog } from '@/components/almacen/proveedor-dialog';
import { EstadoEgresoBadge } from '@/components/compras-gastos/estado-egreso';
import { EncabezadoPantalla } from '@/components/encabezado-pantalla';
import { Aviso } from '@/components/ui/aviso';
import { Indicador } from '@/components/ui/indicador';
import { TablaDatos, Truncado } from '@/components/ui/tabla-datos';
import { usePermisos } from '@/hooks/use-permisos';
import { formatearFecha, formatearMonto } from '@/lib/format';
import type { DatosDeProveedor } from '@/types/almacen';
import type {
    ComprasAlProveedor,
    CompradoAlProveedor,
    MontosDeProveedor,
} from '@/types/egresos';

type Props = {
    proveedor: DatosDeProveedor & {
        /** Las compras que entraron al almacén con su factura. */
        recepciones: number;
    };
    /** Lo que se le pidió y se le pagó; null si la persona no ve las compras. */
    compras: ComprasAlProveedor | null;
};

/**
 * Los soles como número principal y, debajo, lo que haya en dólares: no se
 * suman.
 */
function cifras(
    montos: MontosDeProveedor[],
    campo: 'comprado' | 'pagado' | 'por_pagar',
) {
    const [soles, ...otras] = montos;
    const enOtraMoneda = otras.filter((monto) => monto[campo] > 0);

    // Un proveedor al que solo se le compra en dólares se lee en dólares.
    if (soles[campo] === 0 && enOtraMoneda.length > 0) {
        const [principal, ...resto] = enOtraMoneda;

        return {
            valor: formatearMonto(principal.simbolo, principal[campo]),
            pie: resto
                .map((monto) => formatearMonto(monto.simbolo, monto[campo]))
                .join(' · '),
        };
    }

    return {
        valor: formatearMonto(soles.simbolo, soles[campo]),
        pie: enOtraMoneda
            .map((monto) => formatearMonto(monto.simbolo, monto[campo]))
            .join(' · '),
    };
}

/** Si la última vez costó más o menos que la anterior. */
function Variacion({ articulo }: { articulo: CompradoAlProveedor }) {
    if (
        articulo.precio_anterior === null ||
        articulo.precio_anterior === articulo.ultimo_precio
    ) {
        return null;
    }

    const subio = articulo.ultimo_precio > articulo.precio_anterior;
    const Icono = subio ? ArrowUp : ArrowDown;

    return (
        <span
            className={
                subio
                    ? 'flex items-center justify-end gap-0.5 text-xs text-red-700 dark:text-red-400'
                    : 'flex items-center justify-end gap-0.5 text-xs text-emerald-700 dark:text-emerald-400'
            }
        >
            <Icono className="size-3" />
            antes {formatearMonto(articulo.simbolo, articulo.precio_anterior)}
        </span>
    );
}

function Seccion({
    titulo,
    cuenta,
    children,
}: {
    titulo: string;
    cuenta: number;
    children: React.ReactNode;
}) {
    return (
        <section className="flex flex-col gap-2">
            <h2 className="flex items-center gap-2 text-sm font-semibold">
                {titulo}
                <span className="rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground tabular-nums">
                    {cuenta}
                </span>
            </h2>
            {children}
        </section>
    );
}

/**
 * La ficha de un proveedor: cuánto se le compró, cuánto se le pagó y cuánto
 * se le debe; sus pedidos de compra y vales de gasto, sus pagos, qué se le
 * compra y a qué precio, y las cotizaciones que mandó.
 */
export default function ProveedorShow({ proveedor, compras }: Props) {
    const { puede } = usePermisos();
    const nombre = proveedor.nombre_comercial ?? proveedor.razon_social;

    setLayoutProps({
        breadcrumbs: migasAlmacen(
            { title: 'Proveedores', href: proveedores.index().url },
            { title: nombre, href: proveedores.show(proveedor.id).url },
        ),
    });

    const comprado = compras && cifras(compras.resumen.montos, 'comprado');
    const pagado = compras && cifras(compras.resumen.montos, 'pagado');
    const porPagar = compras && cifras(compras.resumen.montos, 'por_pagar');
    const debe =
        compras?.resumen.montos.some((monto) => monto.por_pagar > 0) ?? false;

    return (
        <div className="mx-auto flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-4 md:p-6">
            <Head title={nombre} />

            <EncabezadoPantalla
                titulo={nombre}
                descripcion={[
                    proveedor.ruc ? `RUC ${proveedor.ruc}` : 'Sin RUC',
                    proveedor.nombre_comercial && proveedor.razon_social,
                ]
                    .filter(Boolean)
                    .join(' · ')}
                icono={Truck}
                acciones={
                    <>
                        {!proveedor.activo && (
                            <EstadoDocumento tono="anulado">
                                Inactivo
                            </EstadoDocumento>
                        )}
                        {puede('almacen.catalogo') && (
                            <ProveedorDialog proveedor={proveedor} />
                        )}
                    </>
                }
            />

            <AlmacenNav actual="proveedores" />

            {compras && comprado && pagado && porPagar && (
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <Indicador
                        icono={<ShoppingCart className="size-5" />}
                        label="Comprado"
                        valor={comprado.valor}
                        pie={comprado.pie}
                        color="bg-blue-500/10 text-blue-600 dark:text-blue-400"
                    />
                    <Indicador
                        icono={<CircleCheck className="size-5" />}
                        label="Pagado"
                        valor={pagado.valor}
                        pie={
                            [
                                pagado.pie,
                                compras.resumen.ultimo_pago &&
                                    `último pago el ${formatearFecha(compras.resumen.ultimo_pago)}`,
                            ]
                                .filter(Boolean)
                                .join(' · ') || null
                        }
                        color="bg-emerald-500/10 text-emerald-600 dark:text-emerald-400"
                    />
                    <Indicador
                        icono={<Banknote className="size-5" />}
                        label="Se le debe"
                        valor={porPagar.valor}
                        pie={
                            [
                                porPagar.pie,
                                compras.resumen.vencidos > 0 &&
                                    `${compras.resumen.vencidos} ${compras.resumen.vencidos === 1 ? 'vencido' : 'vencidos'}`,
                            ]
                                .filter(Boolean)
                                .join(' · ') || (debe ? null : 'Al día')
                        }
                        tono={compras.resumen.vencidos > 0 ? 'rojo' : 'normal'}
                        color="bg-sky-500/10 text-sky-600 dark:text-sky-400"
                    />
                    <Indicador
                        icono={<FileText className="size-5" />}
                        label="Pedidos y vales aprobados"
                        valor={compras.resumen.documentos}
                        pie={
                            compras.resumen.ultimo
                                ? `último el ${formatearFecha(compras.resumen.ultimo)}${
                                      compras.resumen.por_aprobar > 0
                                          ? ` · ${compras.resumen.por_aprobar} por aprobar`
                                          : ''
                                  }`
                                : 'Todavía no se le compró'
                        }
                    />
                </div>
            )}

            <dl className="grid gap-x-6 gap-y-3 rounded-xl border bg-card p-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <Dato titulo="Contacto">{proveedor.contacto ?? '—'}</Dato>
                <Dato titulo="Teléfono">{proveedor.telefono ?? '—'}</Dato>
                <Dato titulo="Correo">{proveedor.email ?? '—'}</Dato>
                <Dato titulo="Condición de pago">
                    {proveedor.condicion_pago ?? '—'}
                </Dato>
                <Dato titulo="Cuenta para pagarle">
                    {proveedor.cuenta_pago ?? '—'}
                </Dato>
                <Dato titulo="Dirección">{proveedor.direccion ?? '—'}</Dato>
                <Dato titulo="Recepciones en el almacén">
                    {proveedor.recepciones}
                </Dato>
                <Dato titulo="Notas">{proveedor.notas ?? '—'}</Dato>
            </dl>

            {compras === null ? (
                <Aviso tono="info">
                    Lo que se le pidió y se le pagó lo ve quien tiene acceso a
                    los pedidos de compra o a los vales de gasto.
                </Aviso>
            ) : (
                <>
                    <Seccion
                        titulo="Pedidos de compra y vales de gasto"
                        cuenta={compras.documentos.length}
                    >
                        <TablaDatos
                            filas={compras.documentos}
                            clave={(pedido) => pedido.clave}
                            vacio="Todavía no se le hizo ningún pedido."
                            onFila={(pedido) => router.visit(pedido.url)}
                            claseFila={(pedido) =>
                                pedido.grupo === 'sin_efecto'
                                    ? 'opacity-60'
                                    : undefined
                            }
                            columnas={[
                                {
                                    clave: 'numero',
                                    titulo: 'Documento',
                                    ancho: 'w-28',
                                    className: 'font-mono text-xs',
                                    celda: (pedido) => pedido.numero,
                                },
                                {
                                    clave: 'fecha',
                                    titulo: 'Pedido el',
                                    ancho: 'w-28',
                                    celda: (pedido) =>
                                        formatearFecha(pedido.fecha),
                                },
                                {
                                    clave: 'concepto',
                                    titulo: 'Para qué',
                                    claseColumna: 'min-w-48',
                                    className: 'text-sm',
                                    celda: (pedido) => (
                                        <Truncado>{pedido.concepto}</Truncado>
                                    ),
                                },
                                {
                                    clave: 'total',
                                    titulo: 'Pedido',
                                    ancho: 'w-32',
                                    alinear: 'derecha',
                                    className:
                                        'text-sm font-semibold tabular-nums',
                                    celda: (pedido) =>
                                        formatearMonto(
                                            pedido.simbolo,
                                            pedido.total,
                                        ),
                                },
                                {
                                    clave: 'pagado',
                                    titulo: 'Pagado',
                                    ancho: 'w-32',
                                    alinear: 'derecha',
                                    className: 'text-sm tabular-nums',
                                    celda: (pedido) =>
                                        pedido.pagado > 0
                                            ? formatearMonto(
                                                  pedido.simbolo,
                                                  pedido.pagado,
                                              )
                                            : '—',
                                },
                                {
                                    clave: 'por_pagar',
                                    titulo: 'Se debe',
                                    ancho: 'w-32',
                                    alinear: 'derecha',
                                    className: 'text-sm tabular-nums',
                                    celda: (pedido) =>
                                        pedido.por_pagar > 0
                                            ? formatearMonto(
                                                  pedido.simbolo,
                                                  pedido.por_pagar,
                                              )
                                            : '—',
                                },
                                {
                                    clave: 'estado',
                                    titulo: 'Estado',
                                    ancho: 'w-32',
                                    celda: (pedido) => (
                                        <EstadoEgresoBadge egreso={pedido} />
                                    ),
                                },
                            ]}
                        />
                    </Seccion>

                    <Seccion titulo="Pagos" cuenta={compras.pagos.length}>
                        <TablaDatos
                            filas={compras.pagos}
                            clave={(pago) => pago.id}
                            vacio="Todavía no se le anotó ningún pago."
                            columnas={[
                                {
                                    clave: 'fecha',
                                    titulo: 'Pagado el',
                                    ancho: 'w-28',
                                    celda: (pago) => formatearFecha(pago.fecha),
                                },
                                {
                                    clave: 'pedido',
                                    titulo: 'Pedido',
                                    ancho: 'w-28',
                                    celda: (pago) => (
                                        <Link
                                            href={pago.pedido_url}
                                            className="font-mono text-xs underline-offset-2 hover:underline"
                                        >
                                            {pago.pedido}
                                        </Link>
                                    ),
                                },
                                {
                                    clave: 'monto',
                                    titulo: 'Monto',
                                    ancho: 'w-32',
                                    alinear: 'derecha',
                                    className:
                                        'text-sm font-semibold tabular-nums',
                                    celda: (pago) =>
                                        formatearMonto(
                                            pago.simbolo,
                                            pago.monto,
                                        ),
                                },
                                {
                                    clave: 'medio',
                                    titulo: 'Cómo se pagó',
                                    claseColumna: 'min-w-48',
                                    className: 'text-sm',
                                    celda: (pago) => (
                                        <>
                                            <Truncado>
                                                {[pago.medio, pago.cuenta]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </Truncado>
                                            {pago.anoto && (
                                                <Truncado className="text-xs text-muted-foreground">
                                                    {`Lo anotó ${pago.anoto}`}
                                                </Truncado>
                                            )}
                                        </>
                                    ),
                                },
                                {
                                    clave: 'operacion',
                                    titulo: 'N.° de operación',
                                    ancho: 'w-40',
                                    className: 'font-mono text-xs',
                                    celda: (pago) =>
                                        pago.numero_operacion ?? '—',
                                },
                                {
                                    clave: 'voucher',
                                    ancho: 'w-24',
                                    alinear: 'derecha',
                                    conAcciones: true,
                                    celda: (pago) =>
                                        pago.voucher_url && (
                                            <a
                                                href={pago.voucher_url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="text-sm underline-offset-2 hover:underline"
                                            >
                                                Voucher
                                            </a>
                                        ),
                                },
                            ]}
                        />
                    </Seccion>

                    <Seccion
                        titulo="Qué se le compra"
                        cuenta={compras.articulos.length}
                    >
                        <TablaDatos
                            filas={compras.articulos}
                            clave={(articulo) => articulo.clave}
                            vacio="Sale de sus pedidos aprobados: todavía no hay ninguno."
                            columnas={[
                                {
                                    clave: 'nombre',
                                    titulo: 'Artículo o servicio',
                                    claseColumna: 'min-w-56',
                                    className: 'text-sm',
                                    celda: (articulo) => (
                                        <>
                                            <Truncado className="font-medium">
                                                {articulo.nombre}
                                            </Truncado>
                                            <span className="text-xs text-muted-foreground">
                                                {articulo.es_servicio
                                                    ? 'Servicio'
                                                    : articulo.codigo}
                                            </span>
                                        </>
                                    ),
                                },
                                {
                                    clave: 'veces',
                                    titulo: 'Pedidos',
                                    ancho: 'w-24',
                                    alinear: 'derecha',
                                    className: 'text-sm tabular-nums',
                                    celda: (articulo) => articulo.veces,
                                },
                                {
                                    clave: 'cantidad',
                                    titulo: 'Cantidad',
                                    ancho: 'w-28',
                                    alinear: 'derecha',
                                    className: 'text-sm tabular-nums',
                                    celda: (articulo) =>
                                        `${articulo.cantidad.toLocaleString('es-PE')} ${articulo.unidad}`,
                                },
                                {
                                    clave: 'precio',
                                    titulo: 'Último precio',
                                    ancho: 'w-40',
                                    alinear: 'derecha',
                                    className: 'text-sm tabular-nums',
                                    celda: (articulo) => (
                                        <>
                                            <span className="font-semibold">
                                                {formatearMonto(
                                                    articulo.simbolo,
                                                    articulo.ultimo_precio,
                                                )}
                                            </span>
                                            <Variacion articulo={articulo} />
                                        </>
                                    ),
                                },
                                {
                                    clave: 'ultima',
                                    titulo: 'Última vez',
                                    ancho: 'w-36',
                                    className: 'text-sm',
                                    celda: (articulo) => (
                                        <>
                                            {formatearFecha(
                                                articulo.ultima_fecha,
                                            )}
                                            <span className="block font-mono text-xs text-muted-foreground">
                                                {articulo.ultimo_pedido}
                                            </span>
                                        </>
                                    ),
                                },
                            ]}
                        />
                    </Seccion>

                    <Seccion
                        titulo="Cotizaciones que mandó"
                        cuenta={compras.cotizaciones.length}
                    >
                        {compras.cotizaciones.length === 0 ? (
                            <p className="rounded-xl border border-dashed p-4 text-sm text-muted-foreground">
                                Ningún pedido suyo tiene una cotización adjunta.
                            </p>
                        ) : (
                            <ul className="grid gap-2 md:grid-cols-2 xl:grid-cols-3">
                                {compras.cotizaciones.map((cotizacion) => (
                                    <li key={cotizacion.id}>
                                        <a
                                            href={cotizacion.url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="flex min-h-14 items-center gap-3 rounded-lg border bg-card p-3 text-sm transition-colors hover:bg-accent/50"
                                        >
                                            <FileText className="size-4 shrink-0 text-muted-foreground" />
                                            <span className="flex min-w-0 flex-col">
                                                <span className="truncate font-medium">
                                                    {cotizacion.nombre}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    {cotizacion.pedido} ·{' '}
                                                    {formatearFecha(
                                                        cotizacion.fecha,
                                                    )}
                                                </span>
                                            </span>
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Seccion>
                </>
            )}
        </div>
    );
}
