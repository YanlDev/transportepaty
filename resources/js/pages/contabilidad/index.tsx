import { Head, Link } from '@inertiajs/react';
import {
    Banknote,
    ChartNoAxesColumn,
    Download,
    HandCoins,
    Landmark,
    ListChecks,
    Lock,
    Receipt,
    Undo2,
} from 'lucide-react';
import { useState } from 'react';
import cobros from '@/actions/App/Http/Controllers/CobroController';
import contabilidad from '@/actions/App/Http/Controllers/ContabilidadController';
import cuentas from '@/actions/App/Http/Controllers/CuentaBancariaController';
import detracciones from '@/actions/App/Http/Controllers/DetraccionController';
import { importar } from '@/actions/App/Http/Controllers/FacturaController';
import reporte from '@/actions/App/Http/Controllers/ReporteCobranzaController';
import retornosVacios from '@/actions/App/Http/Controllers/RetornoVacioController';
import { BandejaPorAsociar } from '@/components/contabilidad/bandeja-por-asociar';
import { BarraSeleccion } from '@/components/contabilidad/barra-seleccion';
import { CierreDeMesDialog } from '@/components/contabilidad/cierre-de-mes-dialog';
import { CorrelativoFaltante } from '@/components/contabilidad/correlativo-faltante';
import { FacturasAnuladas } from '@/components/contabilidad/facturas-anuladas';
import { RegistrarCobroDialog } from '@/components/contabilidad/registrar-cobro-dialog';
import { ResultadoImportacion } from '@/components/contabilidad/resultado-importacion';
import { ResumenCobranza } from '@/components/contabilidad/resumen-cobranza';
import { TablaCobranza } from '@/components/contabilidad/tabla-cobranza';
import { TarjetaCobranza } from '@/components/contabilidad/tarjeta-cobranza';
import { EmptyState } from '@/components/empty-state';
import { EncabezadoPantalla } from '@/components/encabezado-pantalla';
import { FiltroRangoFechas } from '@/components/filtro-rango-fechas';
import { FiltroSelect } from '@/components/filtro-select';
import { FiltrosBarra } from '@/components/filtros-barra';
import { ListadoResponsivo } from '@/components/listado-responsivo';
import { BotonSubirPdf, ZonaSoltarPdf } from '@/components/subida-pdf';
import type { DocumentoPdf } from '@/components/subida-pdf';
import { Button } from '@/components/ui/button';
import { Paginacion } from '@/components/ui/paginacion';
import { useContabilidadFiltros } from '@/hooks/use-contabilidad-filtros';
import { usePermisos } from '@/hooks/use-permisos';
import { agruparViajes } from '@/lib/agrupar-viajes';
import { aSeleccion, esFacturable } from '@/lib/cobranza';
import type {
    CuentaOpcion,
    ClienteDeCobro,
    CorrelativoFaltante as SerieFaltante,
    CuentaDeCobro,
    FacturaAnulada,
    FacturaPorCobrar,
    MesDeCobranza,
    FacturaPorAsociar,
    FiltrosContabilidad,
    ResumenCobranza as Resumen,
    ViajeContable,
    ViajeSeleccionado,
} from '@/types/contabilidad';
import type { EnumOption, Paginator } from '@/types/fleet';

type Props = {
    viajes: Paginator<ViajeContable>;
    filtros: FiltrosContabilidad;
    resumen: Resumen;
    estados: EnumOption[];
    monedas: EnumOption[];
    clientes: EnumOption[];
    tiposCarga: EnumOption[];
    meses: EnumOption[];
    cuentas: CuentaOpcion[];
    facturasPorAsociar: FacturaPorAsociar[];
    facturasAnuladas: FacturaAnulada[];
    cuentasDeCobro: CuentaDeCobro[];
    clientesDeCobro: ClienteDeCobro[];
    facturasPorCobrar: FacturaPorCobrar[];
    correlativo: SerieFaltante[];
    cierres: MesDeCobranza[];
};

const FACTURAS: DocumentoPdf = {
    boton: 'Subir facturas',
    plural: 'las facturas',
};

/** Las otras pantallas de la cobranza, en el orden en que se recorren. */
const SECCIONES = [
    { texto: 'Resumen', icono: ChartNoAxesColumn, href: reporte.index() },
    { texto: 'Cobros', icono: ListChecks, href: cobros.index() },
    { texto: 'Detracciones', icono: Banknote, href: detracciones.index() },
    { texto: 'Retornos vacíos', icono: Undo2, href: retornosVacios.index() },
    { texto: 'Cuentas', icono: Landmark, href: cuentas.index() },
];

export default function ContabilidadIndex({
    viajes: paginador,
    filtros,
    resumen,
    estados,
    monedas,
    clientes,
    tiposCarga,
    meses,
    cuentas: cuentasBancarias,
    facturasPorAsociar,
    facturasAnuladas,
    cuentasDeCobro,
    clientesDeCobro,
    facturasPorCobrar,
    correlativo,
    cierres,
}: Props) {
    const { puede } = usePermisos();
    const puedeFacturar = puede('cobranza.gestionar');
    const { buscar, setBuscar, aplicar } = useContabilidadFiltros(filtros);

    // Solo id y N° de GR, no el viaje entero: la fila se re-renderiza en cada
    // visita de Inertia y guardar el objeto dejaría copias viejas en la
    // selección. Sobrevive al cambio de página (la paginación preserva el
    // estado) para poder juntar en una factura viajes de páginas distintas.
    const [seleccion, setSeleccion] = useState<ViajeSeleccionado[]>([]);

    const filas = agruparViajes(paginador.data);

    // «Marcar todos» toma solo lo que todavía no se facturó: sumarle una
    // segunda factura a un viaje (la estadía, por ejemplo) es un caso puntual
    // y se marca fila por fila.
    const facturables = paginador.data.filter(
        (viaje) => viaje.facturas.length === 0 && esFacturable(viaje),
    );

    // El rango cuenta como un solo filtro aunque viaje en dos fechas.
    const filtrosActivos = [
        filtros.cliente,
        filtros.estado,
        filtros.tipo_carga,
        filtros.mes ?? filtros.desde ?? filtros.hasta,
    ].filter(Boolean).length;

    // Los filtros que van en el enlace de descarga: el archivo tiene que
    // traer el mismo recorte que se está viendo. Los vacíos se sacan para no
    // mandar `?cliente=` y que el servidor lo lea como un filtro puesto.
    const filtrosAplicados = Object.fromEntries(
        Object.entries(filtros).filter(([, valor]) => Boolean(valor)),
    ) as Record<string, string>;

    return (
        <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <Head title="Contabilidad" />

            {/* Arriba solo lo que se hace todos los días —subir facturas,
                registrar un cobro, bajar el Excel—. Las otras pantallas de la
                cobranza van en su propia fila, como secciones, para que no
                compitan con esos botones. */}
            <EncabezadoPantalla
                titulo="Contabilidad"
                descripcion="Qué se facturó, qué se cobró y qué falta, GR por GR."
                icono={Receipt}
                acciones={
                    <>
                        {/* Un <a> y no un <Link>: la respuesta es un archivo,
                            y una visita de Inertia no sabe qué hacer con eso. */}
                        <Button asChild variant="outline">
                            <a
                                href={contabilidad.exportar.url({
                                    query: filtrosAplicados,
                                })}
                            >
                                <Download className="size-4" />
                                Excel
                            </a>
                        </Button>

                        {puedeFacturar && (
                            <RegistrarCobroDialog
                                cuentas={cuentasDeCobro}
                                clientes={clientesDeCobro}
                                facturas={facturasPorCobrar}
                                trigger={
                                    <Button variant="outline">
                                        <HandCoins className="size-4" />
                                        Registrar cobro
                                    </Button>
                                }
                            />
                        )}

                        {/* Las facturas se suben en PDF, con el botón o
                            soltándolas en la pantalla: el sistema las lee y
                            las asocia con las GR que citan. */}
                        {puedeFacturar && (
                            <BotonSubirPdf
                                url={importar().url}
                                documento={FACTURAS}
                            />
                        )}
                    </>
                }
            />

            <nav
                aria-label="Secciones de contabilidad"
                className="-mt-2 flex items-center gap-1 overflow-x-auto border-b pb-2"
            >
                {SECCIONES.map(({ texto, icono: Icono, href }) => (
                    <Button
                        key={texto}
                        asChild
                        variant="ghost"
                        size="sm"
                        className="shrink-0 text-muted-foreground hover:text-foreground"
                    >
                        <Link href={href} prefetch>
                            <Icono className="size-4" />
                            {texto}
                        </Link>
                    </Button>
                ))}

                <CierreDeMesDialog
                    meses={cierres}
                    puedeCerrar={puede('cobranza.cerrar_mes')}
                    trigger={
                        <Button
                            variant="ghost"
                            size="sm"
                            className="ml-auto shrink-0 text-muted-foreground hover:text-foreground"
                        >
                            <Lock className="size-4" />
                            Cierre de mes
                        </Button>
                    }
                />
            </nav>

            <ResumenCobranza
                resumen={resumen}
                mesActivo={filtros.mes}
                onMes={(mes) =>
                    aplicar({
                        mes: filtros.mes === mes ? null : mes,
                        desde: null,
                        hasta: null,
                    })
                }
                onSinEntidad={() => aplicar({ estado: 'sin_entidad' })}
            />

            {puedeFacturar && (
                <ZonaSoltarPdf url={importar().url} documento={FACTURAS} />
            )}
            <ResultadoImportacion />

            <BandejaPorAsociar
                facturas={facturasPorAsociar}
                puedeGestionar={puedeFacturar}
            />

            <FiltrosBarra
                buscar={buscar}
                onBuscar={setBuscar}
                placeholder="Buscar por placa, conductor, cliente, N° de GR o N° de factura..."
                etiquetaBusqueda="Buscar en la cobranza"
                activos={filtrosActivos}
                onLimpiar={() =>
                    aplicar({
                        cliente: null,
                        estado: null,
                        tipo_carga: null,
                        mes: null,
                        desde: null,
                        hasta: null,
                    })
                }
            >
                <FiltroSelect
                    valor={filtros.estado}
                    onCambio={(estado) => aplicar({ estado })}
                    todos="Todos los estados"
                    etiqueta="Estado"
                    opciones={estados}
                />
                <FiltroSelect
                    valor={filtros.cliente}
                    onCambio={(cliente) => aplicar({ cliente })}
                    todos="Todos los clientes"
                    etiqueta="Cliente"
                    opciones={clientes}
                />
                <FiltroSelect
                    valor={filtros.tipo_carga}
                    onCambio={(tipo_carga) => aplicar({ tipo_carga })}
                    todos="Todos los tipos de carga"
                    etiqueta="Carga"
                    opciones={tiposCarga}
                />
                {/* El mes y el rango dicen lo mismo de dos formas, así que
                    viven en el mismo calendario y se excluyen: elegir uno
                    limpia el otro en vez de intersectarse y devolver un
                    resultado que nadie pidió. */}
                <FiltroRangoFechas
                    desde={filtros.desde}
                    hasta={filtros.hasta}
                    mes={filtros.mes}
                    meses={meses}
                    onCambio={aplicar}
                />
            </FiltrosBarra>

            {seleccion.length > 0 && puedeFacturar && (
                <BarraSeleccion
                    seleccion={seleccion}
                    onQuitar={(viajeId) =>
                        setSeleccion(
                            seleccion.filter((viaje) => viaje.id !== viajeId),
                        )
                    }
                    onListo={() => setSeleccion([])}
                />
            )}

            <ListadoResponsivo
                items={filas}
                clave={({ viaje }) => viaje.id}
                vacio={
                    <EmptyState
                        icono={<Receipt className="size-7" />}
                        titulo="No hay viajes para mostrar"
                        descripcion="Ajusta los filtros o la búsqueda."
                    />
                }
                tarjeta={({ viaje, colorGrupo }) => (
                    <TarjetaCobranza
                        viaje={viaje}
                        colorGrupo={colorGrupo}
                        puedeFacturar={puedeFacturar}
                        seleccionado={seleccion.some(
                            (elegido) => elegido.id === viaje.id,
                        )}
                        onSeleccionar={(elegido) =>
                            setSeleccion(
                                seleccion.some((otro) => otro.id === elegido.id)
                                    ? seleccion.filter(
                                          (otro) => otro.id !== elegido.id,
                                      )
                                    : [...seleccion, aSeleccion(elegido)],
                            )
                        }
                    />
                )}
                tabla={
                    <TablaCobranza
                        filas={filas}
                        facturables={facturables}
                        cuentas={cuentasBancarias}
                        monedas={monedas}
                        puedeFacturar={puedeFacturar}
                        seleccion={seleccion}
                        onSeleccion={setSeleccion}
                    />
                }
            />

            {paginador.data.length > 0 && (
                <Paginacion paginador={paginador} preservarEstado />
            )}

            <CorrelativoFaltante
                series={correlativo}
                puedeExplicar={puedeFacturar}
            />

            <FacturasAnuladas facturas={facturasAnuladas} />
        </div>
    );
}

ContabilidadIndex.layout = {
    breadcrumbs: [{ title: 'Contabilidad', href: contabilidad.index().url }],
};
