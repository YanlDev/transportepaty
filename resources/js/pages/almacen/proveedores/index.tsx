import { Head, Link, setLayoutProps } from '@inertiajs/react';
import { Truck } from 'lucide-react';
import proveedores from '@/actions/App/Http/Controllers/Almacen/ProveedorController';
import { AlmacenNav, migasAlmacen } from '@/components/almacen/almacen-nav';
import { EstadoDocumento } from '@/components/almacen/estado-documento';
import { ProveedorDialog } from '@/components/almacen/proveedor-dialog';
import { EmptyState } from '@/components/empty-state';
import { EncabezadoPantalla } from '@/components/encabezado-pantalla';
import { Input } from '@/components/ui/input';
import { Paginacion } from '@/components/ui/paginacion';
import { Segmentado } from '@/components/ui/segmentado';
import { useFiltros } from '@/hooks/use-filtros';
import { usePermisos } from '@/hooks/use-permisos';
import { formatearFecha, formatearMonto, formatearSoles } from '@/lib/format';
import type { Proveedor } from '@/types/almacen';
import type { Paginator } from '@/types/fleet';

type Props = {
    proveedores: Paginator<Proveedor>;
    filtros: { buscar: string; orden: string | null };
    /** Si la persona ve los pedidos de compra o los vales de gasto: de ahí salen las cifras. */
    veCompras: boolean;
};

type Orden = 'nombre' | 'frecuentes';

/**
 * A quién se le compra, con cuántos pedidos se le hicieron, cuánto suman y
 * cuánto se le debe. Cada proveedor abre su ficha.
 */
export default function ProveedoresIndex({
    proveedores: paginador,
    filtros,
    veCompras,
}: Props) {
    const { puede } = usePermisos();
    const puedeEditar = puede('almacen.catalogo');
    const { buscar, setBuscar, aplicar } = useFiltros(
        filtros,
        proveedores.index().url,
    );

    setLayoutProps({
        breadcrumbs: migasAlmacen({
            title: 'Proveedores',
            href: proveedores.index().url,
        }),
    });

    return (
        <div className="mx-auto flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-4 md:p-6">
            <Head title="Proveedores" />

            <EncabezadoPantalla
                titulo="Proveedores"
                descripcion="A quién se le compran repuestos, lubricantes y servicios."
                icono={Truck}
                acciones={puedeEditar && <ProveedorDialog />}
            />

            <AlmacenNav actual="proveedores" />

            <div className="flex flex-wrap items-center gap-2">
                <Input
                    value={buscar}
                    onChange={(e) => setBuscar(e.target.value)}
                    placeholder="Buscar por razón social, RUC o contacto..."
                    className="h-11 max-w-sm md:h-9"
                />
                {veCompras && (
                    <Segmentado<Orden>
                        aria-label="Orden"
                        variante="suave"
                        valor={
                            filtros.orden === 'frecuentes'
                                ? 'frecuentes'
                                : 'nombre'
                        }
                        onCambiar={(orden) =>
                            aplicar({
                                orden: orden === 'frecuentes' ? orden : null,
                            })
                        }
                        opciones={[
                            { valor: 'nombre', etiqueta: 'A–Z' },
                            {
                                valor: 'frecuentes',
                                etiqueta: 'Más frecuentes',
                            },
                        ]}
                    />
                )}
            </div>

            {paginador.data.length === 0 ? (
                <EmptyState
                    icono={<Truck className="size-7" />}
                    titulo="Todavía no hay proveedores"
                    descripcion="Regístralos acá o al cargar su primera factura."
                />
            ) : (
                <>
                    <ul className="grid gap-2 md:grid-cols-2 xl:grid-cols-3">
                        {paginador.data.map((proveedor) => (
                            <li
                                key={proveedor.id}
                                className="flex flex-col gap-2 rounded-xl border bg-card p-4"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <Link
                                            href={proveedores.show(
                                                proveedor.id,
                                            )}
                                            className="block truncate font-medium underline-offset-2 hover:underline"
                                        >
                                            {proveedor.nombre_comercial ??
                                                proveedor.razon_social}
                                        </Link>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {proveedor.ruc
                                                ? `RUC ${proveedor.ruc}`
                                                : 'Sin RUC'}
                                            {proveedor.nombre_comercial &&
                                                ` · ${proveedor.razon_social}`}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-1">
                                        {!proveedor.activo && (
                                            <EstadoDocumento tono="anulado">
                                                Inactivo
                                            </EstadoDocumento>
                                        )}
                                        {puedeEditar && (
                                            <ProveedorDialog
                                                proveedor={proveedor}
                                            />
                                        )}
                                    </div>
                                </div>
                                {(proveedor.contacto || proveedor.telefono) && (
                                    <p className="text-sm">
                                        {[
                                            proveedor.contacto,
                                            proveedor.telefono,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                )}
                                {proveedor.pedidos && (
                                    <p className="text-sm">
                                        <span className="font-medium tabular-nums">
                                            {proveedor.pedidos.documentos}{' '}
                                            {proveedor.pedidos.documentos === 1
                                                ? 'pedido'
                                                : 'pedidos'}
                                        </span>
                                        {proveedor.pedidos.montos
                                            .filter(
                                                (monto) => monto.comprado > 0,
                                            )
                                            .map(
                                                (monto) =>
                                                    ` · ${formatearMonto(monto.simbolo, monto.comprado)}`,
                                            )}
                                        {proveedor.pedidos.ultimo &&
                                            ` · último el ${formatearFecha(proveedor.pedidos.ultimo)}`}
                                        {proveedor.pedidos.montos
                                            .filter(
                                                (monto) => monto.por_pagar > 0,
                                            )
                                            .map((monto) => (
                                                <span
                                                    key={monto.moneda}
                                                    className="ml-2 rounded-full bg-sky-500/10 px-2 py-0.5 text-xs font-medium whitespace-nowrap text-sky-700 dark:text-sky-300"
                                                >
                                                    Se le debe{' '}
                                                    {formatearMonto(
                                                        monto.simbolo,
                                                        monto.por_pagar,
                                                    )}
                                                </span>
                                            ))}
                                    </p>
                                )}
                                <p className="text-xs text-muted-foreground">
                                    {proveedor.compras}{' '}
                                    {proveedor.compras === 1
                                        ? 'recepción en almacén'
                                        : 'recepciones en almacén'}
                                    {proveedor.comprado !== null &&
                                        proveedor.compras > 0 &&
                                        ` · ${formatearSoles(proveedor.comprado)} sin IGV`}
                                    {proveedor.comprado_usd !== null &&
                                        proveedor.comprado_usd > 0 &&
                                        ` (de eso, US$ ${proveedor.comprado_usd.toFixed(2)} en facturas en dólares)`}
                                    {proveedor.ultima_compra &&
                                        ` · última el ${formatearFecha(proveedor.ultima_compra)}`}
                                    {proveedor.condicion_pago &&
                                        ` · ${proveedor.condicion_pago}`}
                                </p>
                            </li>
                        ))}
                    </ul>
                    <Paginacion paginador={paginador} />
                </>
            )}
        </div>
    );
}
