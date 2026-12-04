import { Head, Link, router } from '@inertiajs/react';
import {
    Banknote,
    CircleCheck,
    Download,
    Hourglass,
    ReceiptText,
    ShoppingCart,
} from 'lucide-react';
import proveedores from '@/actions/App/Http/Controllers/Almacen/ProveedorController';
import comprasGastos from '@/actions/App/Http/Controllers/ComprasYGastosController';
import { EstadoEgresoBadge } from '@/components/compras-gastos/estado-egreso';
import { EncabezadoPantalla } from '@/components/encabezado-pantalla';
import { FiltroRangoFechas } from '@/components/filtro-rango-fechas';
import { FiltroSelect } from '@/components/filtro-select';
import { FiltrosBarra } from '@/components/filtros-barra';
import { Button } from '@/components/ui/button';
import { Indicador } from '@/components/ui/indicador';
import { Paginacion } from '@/components/ui/paginacion';
import { Segmentado } from '@/components/ui/segmentado';
import { TablaDatos, Truncado } from '@/components/ui/tabla-datos';
import { useFiltros } from '@/hooks/use-filtros';
import { usePermisos } from '@/hooks/use-permisos';
import { formatearFecha, formatearMonto } from '@/lib/format';
import type { Egreso, GrupoEgreso, TotalDeMoneda } from '@/types/egresos';
import type { EnumOption, Paginator } from '@/types/fleet';

type Filtros = {
    desde: string | null;
    hasta: string | null;
    mes: string | null;
    tipo: string | null;
    estado: string | null;
    area: string | null;
    buscar: string | null;
};

type Props = {
    egresos: Paginator<Egreso>;
    totales: TotalDeMoneda[];
    /** Cuántos de los que se ven ya pasaron su fecha de pago. */
    vencidos: number;
    cuentas: Record<'todos' | GrupoEgreso, number>;
    filtros: Filtros;
    areas: EnumOption[];
    meses: EnumOption[];
};

const TIPOS: EnumOption[] = [
    { value: 'compra', label: 'Pedidos de compra' },
    { value: 'gasto', label: 'Vales de gasto' },
];

const SIN_FILTROS: Filtros = {
    desde: null,
    hasta: null,
    mes: null,
    tipo: null,
    estado: null,
    area: null,
    buscar: null,
};

/**
 * Los soles van como número principal; lo que haya en dólares, en la línea
 * de abajo. No se suman: un dólar no es un sol.
 */
function cifras(totales: TotalDeMoneda[], campo: keyof TotalDeMoneda) {
    const [soles, ...otras] = totales;
    const enOtraMoneda = otras.filter((total) => Number(total[campo]) > 0);

    return {
        valor: formatearMonto(soles.simbolo, Number(soles[campo])),
        pie:
            enOtraMoneda.length > 0
                ? enOtraMoneda
                      .map((total) =>
                          formatearMonto(total.simbolo, Number(total[campo])),
                      )
                      .join(' · ')
                : null,
    };
}

/**
 * El registro de compras y gastos: todo lo que se pidió gastar, sea por un
 * pedido de compra o por un vale de gasto, con lo pagado y lo que se debe.
 * Cada fila abre su documento, que es donde están el detalle y los pagos.
 */
export default function ComprasYGastos({
    egresos: paginador,
    totales,
    vencidos,
    cuentas,
    filtros,
    areas,
    meses,
}: Props) {
    const { puede } = usePermisos();
    const { buscar, setBuscar, aplicar } = useFiltros(
        filtros,
        comprasGastos.index().url,
        { conservar: ['areas'] },
    );

    const pedido = cifras(totales, 'pedido');
    const pagado = cifras(totales, 'pagado');
    const porPagar = cifras(totales, 'por_pagar');
    const porAprobar = cifras(totales, 'por_aprobar');

    const activos = [
        filtros.tipo,
        filtros.area,
        filtros.mes ?? filtros.desde ?? filtros.hasta,
    ].filter(Boolean).length;

    // El Excel sale con los mismos filtros que la pantalla.
    const descarga = comprasGastos.exportar({
        query: Object.fromEntries(
            Object.entries({ ...filtros, buscar }).filter(([, valor]) => valor),
        ),
    }).url;

    const proveedor = (fila: Egreso) =>
        fila.proveedor_id !== null && puede('almacen.ver') ? (
            <Link
                href={proveedores.show(fila.proveedor_id)}
                onClick={(evento) => evento.stopPropagation()}
                className="font-medium underline-offset-2 hover:underline"
            >
                {fila.a_quien}
            </Link>
        ) : (
            <span className="font-medium">{fila.a_quien}</span>
        );

    return (
        <div className="mx-auto flex w-full max-w-[1400px] flex-1 flex-col gap-4 p-4 md:p-6">
            <Head title="Compras y gastos" />

            <EncabezadoPantalla
                titulo="Compras y gastos"
                descripcion="Todo lo que se pidió gastar —pedidos de compra y vales de gasto— con lo pagado y lo que se debe."
                icono={ReceiptText}
                acciones={
                    <Button variant="outline" asChild>
                        <a href={descarga}>
                            <Download />
                            Descargar Excel
                        </a>
                    </Button>
                }
            />

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Indicador
                    icono={<ShoppingCart className="size-5" />}
                    label="Pedido"
                    valor={pedido.valor}
                    pie={pedido.pie ?? 'Sin lo rechazado ni lo anulado'}
                    color="bg-blue-500/10 text-blue-600 dark:text-blue-400"
                />
                <Indicador
                    icono={<CircleCheck className="size-5" />}
                    label="Pagado"
                    valor={pagado.valor}
                    pie={pagado.pie}
                    color="bg-emerald-500/10 text-emerald-600 dark:text-emerald-400"
                />
                <Indicador
                    icono={<Banknote className="size-5" />}
                    label="Por pagar"
                    valor={porPagar.valor}
                    pie={
                        <>
                            {porPagar.pie}
                            {porPagar.pie && vencidos > 0 && ' · '}
                            {vencidos > 0 &&
                                `${vencidos} ${vencidos === 1 ? 'vencido' : 'vencidos'}`}
                        </>
                    }
                    tono={vencidos > 0 ? 'rojo' : 'normal'}
                    color="bg-sky-500/10 text-sky-600 dark:text-sky-400"
                />
                <Indicador
                    icono={<Hourglass className="size-5" />}
                    label="Por aprobar"
                    valor={porAprobar.valor}
                    pie={porAprobar.pie}
                    color="bg-amber-500/10 text-amber-600 dark:text-amber-400"
                />
            </div>

            <Segmentado
                aria-label="Estado"
                valor={filtros.estado ?? 'todos'}
                onCambiar={(estado) =>
                    aplicar({ estado: estado === 'todos' ? null : estado })
                }
                opciones={[
                    {
                        valor: 'todos',
                        etiqueta: 'Todos',
                        cuenta: cuentas.todos,
                    },
                    {
                        valor: 'por_aprobar',
                        etiqueta: 'Por aprobar',
                        cuenta: cuentas.por_aprobar,
                    },
                    {
                        valor: 'por_pagar',
                        etiqueta: 'Por pagar',
                        cuenta: cuentas.por_pagar,
                    },
                    {
                        valor: 'pagado',
                        etiqueta: 'Pagados',
                        cuenta: cuentas.pagado,
                    },
                    {
                        valor: 'sin_efecto',
                        etiqueta: 'Rechazados y anulados',
                        cuenta: cuentas.sin_efecto,
                    },
                ]}
            />

            <FiltrosBarra
                buscar={buscar}
                onBuscar={setBuscar}
                placeholder="Buscar por proveedor, RUC, número, concepto o quién pidió..."
                etiquetaBusqueda="Buscar en compras y gastos"
                activos={activos}
                onLimpiar={() => {
                    setBuscar('');
                    aplicar({ ...SIN_FILTROS, estado: filtros.estado });
                }}
            >
                <FiltroSelect
                    valor={filtros.tipo}
                    onCambio={(tipo) => aplicar({ tipo })}
                    todos="Compras y gastos"
                    etiqueta="Tipo"
                    opciones={TIPOS}
                />
                <FiltroSelect
                    valor={filtros.area}
                    onCambio={(area) => aplicar({ area })}
                    todos="Todas las áreas"
                    etiqueta="Área"
                    opciones={areas}
                />
                <FiltroRangoFechas
                    desde={filtros.desde}
                    hasta={filtros.hasta}
                    mes={filtros.mes}
                    meses={meses}
                    onCambio={aplicar}
                    etiqueta="Pedido el"
                />
            </FiltrosBarra>

            <TablaDatos
                filas={paginador.data}
                clave={(fila) => fila.clave}
                vacio="No hay compras ni gastos con esos filtros."
                onFila={(fila) => router.visit(fila.url)}
                claseFila={(fila) =>
                    fila.grupo === 'sin_efecto' ? 'opacity-60' : undefined
                }
                tarjeta={(fila) => (
                    <Link
                        href={fila.url}
                        className="flex flex-col gap-2 rounded-xl border bg-card p-4"
                    >
                        <span className="flex items-start justify-between gap-2">
                            <span className="flex min-w-0 flex-col">
                                <span className="font-mono text-xs text-muted-foreground">
                                    {fila.numero} · {fila.tipo_label}
                                </span>
                                <span className="truncate font-medium">
                                    {fila.a_quien}
                                </span>
                            </span>
                            <span className="text-base font-semibold whitespace-nowrap tabular-nums">
                                {formatearMonto(fila.simbolo, fila.total)}
                            </span>
                        </span>
                        <span className="line-clamp-2 text-sm text-muted-foreground">
                            {fila.concepto}
                        </span>
                        <span className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                            <span>
                                {formatearFecha(fila.fecha)}
                                {fila.area_label && ` · ${fila.area_label}`}
                            </span>
                            <EstadoEgresoBadge egreso={fila} />
                        </span>
                        {fila.por_pagar > 0 && (
                            <span className="text-xs">
                                Falta pagar{' '}
                                <span className="font-semibold tabular-nums">
                                    {formatearMonto(
                                        fila.simbolo,
                                        fila.por_pagar,
                                    )}
                                </span>
                            </span>
                        )}
                    </Link>
                )}
                columnas={[
                    {
                        clave: 'numero',
                        titulo: 'Documento',
                        ancho: 'w-36',
                        celda: (fila) => (
                            <>
                                <span className="font-mono text-xs">
                                    {fila.numero}
                                </span>
                                <span className="mt-0.5 block text-xs text-muted-foreground">
                                    {fila.tipo_label}
                                </span>
                            </>
                        ),
                    },
                    {
                        clave: 'fecha',
                        titulo: 'Pedido el',
                        ancho: 'w-28',
                        celda: (fila) => formatearFecha(fila.fecha),
                    },
                    {
                        clave: 'a_quien',
                        titulo: 'A quién y para qué',
                        className: 'text-sm',
                        celda: (fila) => (
                            <>
                                <span className="block truncate">
                                    {proveedor(fila)}
                                </span>
                                <Truncado className="text-xs text-muted-foreground">
                                    {fila.concepto}
                                </Truncado>
                            </>
                        ),
                    },
                    {
                        clave: 'area',
                        titulo: 'Área · pidió',
                        ancho: 'w-[15%]',
                        className: 'text-sm',
                        celda: (fila) => (
                            <>
                                <Truncado>{fila.area_label ?? '—'}</Truncado>
                                <Truncado className="text-xs text-muted-foreground">
                                    {fila.pidio}
                                </Truncado>
                            </>
                        ),
                    },
                    {
                        clave: 'total',
                        titulo: 'Pedido',
                        ancho: 'w-32',
                        alinear: 'derecha',
                        className: 'text-sm font-semibold tabular-nums',
                        celda: (fila) =>
                            formatearMonto(fila.simbolo, fila.total),
                    },
                    {
                        clave: 'pagado',
                        titulo: 'Pagado',
                        ancho: 'w-32',
                        alinear: 'derecha',
                        className: 'text-sm tabular-nums',
                        celda: (fila) =>
                            fila.pagado > 0 ? (
                                <>
                                    {formatearMonto(fila.simbolo, fila.pagado)}
                                    {fila.ultimo_pago && (
                                        <span className="block text-xs text-muted-foreground">
                                            {formatearFecha(fila.ultimo_pago)}
                                        </span>
                                    )}
                                </>
                            ) : (
                                '—'
                            ),
                    },
                    {
                        clave: 'por_pagar',
                        titulo: 'Por pagar',
                        ancho: 'w-40',
                        alinear: 'derecha',
                        className: 'text-sm tabular-nums',
                        celda: (fila) =>
                            fila.por_pagar > 0 ? (
                                <>
                                    <span className="font-semibold">
                                        {formatearMonto(
                                            fila.simbolo,
                                            fila.por_pagar,
                                        )}
                                    </span>
                                    {fila.vence_el && (
                                        <span
                                            className={
                                                fila.vencido
                                                    ? 'block text-xs font-medium text-red-700 dark:text-red-400'
                                                    : 'block text-xs text-muted-foreground'
                                            }
                                        >
                                            {fila.vencido
                                                ? 'Venció el'
                                                : 'Hasta el'}{' '}
                                            {formatearFecha(fila.vence_el)}
                                        </span>
                                    )}
                                </>
                            ) : (
                                '—'
                            ),
                    },
                    {
                        clave: 'estado',
                        titulo: 'Estado',
                        ancho: 'w-32',
                        celda: (fila) => <EstadoEgresoBadge egreso={fila} />,
                    },
                ]}
            />

            <Paginacion paginador={paginador} />
        </div>
    );
}

ComprasYGastos.layout = {
    breadcrumbs: [
        { title: 'Compras y gastos', href: comprasGastos.index().url },
    ],
};
