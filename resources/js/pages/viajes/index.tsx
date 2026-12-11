import { Head, Link, router } from '@inertiajs/react';
import {
    Download,
    FilePenLine,
    FileStack,
    Route,
    Route as RouteIcon,
    Send,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import emisionGre from '@/actions/App/Http/Controllers/EmisionGreController';
import guiasRutas from '@/actions/App/Http/Controllers/GuiaPorAsignarController';
import viajes, { create } from '@/actions/App/Http/Controllers/ViajeController';
import { AccionPrincipalMovil } from '@/components/accion-principal-movil';
import { EmptyState } from '@/components/empty-state';
import { EncabezadoPantalla } from '@/components/encabezado-pantalla';
import { FiltroRangoFechas } from '@/components/filtro-rango-fechas';
import { FiltroSelect } from '@/components/filtro-select';
import { FiltrosBarra } from '@/components/filtros-barra';
import { ListadoResponsivo } from '@/components/listado-responsivo';
import { Button } from '@/components/ui/button';
import { Paginacion } from '@/components/ui/paginacion';
import {
    ReintentarCoincidencias,
    SubirGuias,
    ZonaSoltarGuias,
} from '@/components/viajes/acciones-guias';
import { PesoBfDialog } from '@/components/viajes/peso-bf-dialog';
import type { GuiaSinPeso } from '@/components/viajes/peso-bf-dialog';
import { TablaViajes } from '@/components/viajes/tabla-viajes';
import { ViajeDetalleDialog } from '@/components/viajes/viaje-detalle-dialog';
import { ViajeTarjetaMovil } from '@/components/viajes/viaje-tarjeta-movil';
import { usePermisos } from '@/hooks/use-permisos';
import type { FiltrosViaje } from '@/hooks/use-viaje-filtros';
import { useViajeFiltros } from '@/hooks/use-viaje-filtros';
import { agruparViajes } from '@/lib/agrupar-viajes';
import type { EnumOption, Paginator, ViajeListItem } from '@/types/fleet';

type Props = {
    viajes: Paginator<ViajeListItem>;
    filtros: FiltrosViaje;
    /** Viajes sin tracto, conductor, o carreta resueltos contra el padrón. */
    pendientes: number;
    tiposCarga: EnumOption[];
    clientes: EnumOption[];
    ciudadesDestino: EnumOption[];
    /** Meses con GR emitidas, como atajos del filtro de fechas. */
    meses: EnumOption[];
};

export default function ViajesIndex({
    viajes: paginador,
    filtros,
    pendientes,
    tiposCarga,
    clientes,
    ciudadesDestino,
    meses,
}: Props) {
    const { puede } = usePermisos();
    const puedeRegistrar = puede('viajes.registrar');
    const puedeEditar = puede('viajes.editar');
    const { buscar, setBuscar, aplicar } = useViajeFiltros(filtros);
    const filtrosActivos = [
        filtros.cliente,
        filtros.destino_ciudad,
        filtros.tipo_carga,
        filtros.mes ?? filtros.desde ?? filtros.hasta,
    ].filter(Boolean).length;

    // El Excel sale con los mismos filtros que la pantalla, sin paginar.
    const descarga = viajes.exportar({
        query: Object.fromEntries(
            Object.entries({ ...filtros, buscar }).filter(([, valor]) => valor),
        ),
    }).url;
    const [viajeSeleccionado, setViajeSeleccionado] =
        useState<ViajeListItem | null>(null);
    const filas = agruparViajes(paginador.data);
    const [pedirPeso, setPedirPeso] = useState<GuiaSinPeso[]>([]);
    const [pidiendoPeso, setPidiendoPeso] = useState(false);

    // Apenas termina una subida con GR de bienes fiscalizados, se pide su
    // peso: el PDF no lo trae.
    useEffect(
        () =>
            router.on('flash', (evento) => {
                const guias = (evento as CustomEvent).detail?.flash
                    ?.pedir_peso as GuiaSinPeso[] | undefined;

                if (guias && guias.length > 0) {
                    setPedirPeso(guias);
                    setPidiendoPeso(true);
                }
            }),
        [],
    );

    return (
        <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
            <Head title="Guías de remisión" />

            <EncabezadoPantalla
                titulo="Guías de remisión"
                descripcion="Al subir una GR, queda en «GR por asignar» hasta que alguien la pone en el ticket de su unidad."
                icono={Route}
                acciones={
                    <>
                        <Button asChild variant="outline">
                            <a href={descarga}>
                                <Download className="size-4" />
                                Descargar Excel
                            </a>
                        </Button>
                        <Button asChild variant="outline">
                            <Link href={guiasRutas.index().url}>
                                <FileStack className="size-4" />
                                GR por asignar
                            </Link>
                        </Button>
                    </>
                }
            />

            {/* Arrastrar el PDF desde la carpeta de la GR y soltarlo en la
                pantalla. Solo para quien puede importar: al visor no le sirve
                un cartel que no lleva a nada. */}
            {puedeRegistrar && <ZonaSoltarGuias />}

            <PesoBfDialog
                guias={pedirPeso}
                abierto={pidiendoPeso}
                onAbiertoChange={setPidiendoPeso}
            />

            <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    {/* El total ya lo dice el paginador, así que acá queda
                        solo lo que no se ve en ninguna otra parte. */}
                    {puedeRegistrar && (
                        <p className="hidden text-sm text-muted-foreground md:block">
                            También puedes arrastrar los PDF de las GR a esta
                            pantalla.
                        </p>
                    )}
                </div>

                {puedeRegistrar && (
                    <div className="flex flex-wrap items-center gap-2">
                        {pendientes > 0 && (
                            <ReintentarCoincidencias pendientes={pendientes} />
                        )}
                        {/* En el celular «Emitir GR» es el botón flotante de
                            abajo; acá arriba solo desde md. */}
                        <Button
                            asChild
                            variant="outline"
                            className="max-md:hidden"
                        >
                            <Link href={emisionGre.create()} prefetch>
                                <Send className="size-4" />
                                Emitir GR
                            </Link>
                        </Button>
                        <Button asChild variant="outline">
                            <Link href={create()}>
                                <FilePenLine className="size-4" />
                                Agregar manualmente
                            </Link>
                        </Button>
                        <SubirGuias />
                    </div>
                )}
            </div>

            <FiltrosBarra
                buscar={buscar}
                onBuscar={setBuscar}
                placeholder="Buscar por placa, cliente, conductor, destino o N° de GR..."
                etiquetaBusqueda="Buscar viajes"
                activos={filtrosActivos}
                onLimpiar={() =>
                    aplicar({
                        cliente: null,
                        destino_ciudad: null,
                        tipo_carga: null,
                        desde: null,
                        hasta: null,
                        mes: null,
                    })
                }
            >
                <FiltroSelect
                    valor={filtros.cliente}
                    onCambio={(cliente) => aplicar({ cliente })}
                    todos="Todos los clientes"
                    etiqueta="Cliente"
                    opciones={clientes}
                />
                <FiltroSelect
                    valor={filtros.destino_ciudad}
                    onCambio={(destino_ciudad) => aplicar({ destino_ciudad })}
                    todos="Todos los destinos"
                    etiqueta="Destino"
                    opciones={ciudadesDestino}
                />
                <FiltroSelect
                    valor={filtros.tipo_carga}
                    onCambio={(tipo_carga) => aplicar({ tipo_carga })}
                    todos="Todos los tipos de carga"
                    etiqueta="Carga"
                    opciones={tiposCarga}
                />
                <FiltroRangoFechas
                    desde={filtros.desde}
                    hasta={filtros.hasta}
                    mes={filtros.mes}
                    meses={meses}
                    onCambio={aplicar}
                    etiqueta="Emitida el"
                />
            </FiltrosBarra>

            <ListadoResponsivo
                items={filas}
                clave={({ viaje }) => viaje.id}
                vacio={
                    <EmptyState
                        icono={<RouteIcon className="size-7" />}
                        titulo="No se encontraron viajes"
                        descripcion={
                            filtros.buscar
                                ? 'Ajusta la búsqueda.'
                                : puedeRegistrar
                                  ? 'Sube tus primeras GR para empezar el historial.'
                                  : 'Todavía no se ha subido ninguna GR.'
                        }
                    />
                }
                tarjeta={({ viaje, colorGrupo }) => (
                    <ViajeTarjetaMovil
                        viaje={viaje}
                        tiposCarga={tiposCarga}
                        puedeEditar={puedeEditar}
                        colorGrupo={colorGrupo}
                        onVerDetalle={() => setViajeSeleccionado(viaje)}
                    />
                )}
                tabla={
                    <TablaViajes
                        filas={filas}
                        tiposCarga={tiposCarga}
                        puedeEditar={puedeEditar}
                        onVerDetalle={setViajeSeleccionado}
                    />
                }
            />

            {paginador.data.length > 0 && <Paginacion paginador={paginador} />}

            {puedeRegistrar && (
                <AccionPrincipalMovil
                    href={emisionGre.create()}
                    icono={<Send />}
                >
                    Emitir GR
                </AccionPrincipalMovil>
            )}

            <ViajeDetalleDialog
                viaje={viajeSeleccionado}
                onOpenChange={(abierto) => {
                    if (!abierto) {
                        setViajeSeleccionado(null);
                    }
                }}
            />
        </div>
    );
}

/**
 * La GR no trae qué tipo de carga es —eso solo lo sabe quien clasifica el
 * archivo a mano—, así que se corrige acá mismo con un desplegable en vez de
 * mandar a un formulario aparte. El badge queda neutro (no el color del
 * cliente) para no competir con el chip de `ClienteChip`, que es la señal
 * principal de la fila.
 */

ViajesIndex.layout = {
    breadcrumbs: [{ title: 'Guías de remisión', href: viajes.index().url }],
};
