import { Head, Link, router, setLayoutProps, usePoll } from '@inertiajs/react';
import {
    CalendarCheck,
    CalendarPlus,
    FileStack,
    Search,
    Settings,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import configuracion from '@/actions/App/Http/Controllers/ConfiguracionProgramacionController';
import guiasRutas from '@/actions/App/Http/Controllers/GuiaPorAsignarController';
import vueltas from '@/actions/App/Http/Controllers/VueltaController';
import { EncabezadoPantalla } from '@/components/encabezado-pantalla';
import { Button } from '@/components/ui/button';
import { ChipFiltro } from '@/components/ui/chip-filtro';
import { Input } from '@/components/ui/input';
import { Segmentado } from '@/components/ui/segmentado';
import { DetalleVuelta } from '@/components/vueltas/detalle-vuelta';
import {
    FiltroSalida,
    saleEnRango,
    SIN_RANGO,
} from '@/components/vueltas/filtro-salida';
import type { RangoSalida } from '@/components/vueltas/filtro-salida';
import { GanttVueltas } from '@/components/vueltas/gantt-vueltas';
import { ListaProgramacion } from '@/components/vueltas/lista-programacion';
import { ParaAtender, pendienteDe } from '@/components/vueltas/para-atender';
import { ProgramarVueltaDialog } from '@/components/vueltas/programar-vuelta-dialog';
import { usePermisos } from '@/hooks/use-permisos';
import { CLASES, clasesDeTicket } from '@/lib/clase-carga';
import type { ClaseCarga } from '@/lib/clase-carga';
import { ETAPAS } from '@/lib/etapas';
import { sinGuion } from '@/lib/format';
import type {
    EtapaVuelta,
    OpcionesVuelta,
    TarjetaVuelta,
    Vuelta,
} from '@/types/vueltas';

type Props = OpcionesVuelta & {
    /** Hoy: la fecha de salida que se propone al programar. */
    fecha: string;
    /** Cada ticket abierto en su etapa, y las unidades en base. */
    tablero: TarjetaVuelta[];
    /** Huella de lo que pinta el tablero: si cambia, hay algo nuevo. */
    firmaTablero: string;
    /** Las GR que todavía no están en ningún ticket. */
    guiasPorAsignar: number;
};

type Vista = 'lista' | 'gantt';

const VISTAS = [
    { valor: 'lista', etiqueta: 'Lista' },
    { valor: 'gantt', etiqueta: 'Calendario' },
] as const;

/** El diálogo abierto: para un ticket nuevo o para editar uno. */
type Dialogo = { vuelta: Vuelta | null } | null;

function filtrar(
    lista: TarjetaVuelta[],
    buscar: string,
    salida: RangoSalida,
): TarjetaVuelta[] {
    const texto = sinGuion(buscar.trim());

    return lista.filter(
        (vuelta) =>
            saleEnRango(vuelta.inicio, salida) &&
            (texto === '' ||
                sinGuion(vuelta.placa).includes(texto) ||
                sinGuion(vuelta.codigo ?? '').includes(texto) ||
                (vuelta.conductor ?? '').toLowerCase().includes(texto)),
    );
}

/**
 * La programación: todo nace acá. Abre con lo que hay que atender; debajo,
 * cada ticket por etapa —por salir, en ida, en vuelta, en base— como lista
 * (el más nuevo arriba) o como calendario. Clic en un ticket abre su detalle.
 */
export default function Programacion({
    fecha,
    tablero,
    firmaTablero,
    guiasPorAsignar,
    ...opciones
}: Props) {
    const { puede } = usePermisos();
    const [vista, setVista] = useState<Vista>('lista');
    const [etapa, setEtapa] = useState<EtapaVuelta | null>(null);
    const [clase, setClase] = useState<ClaseCarga | null>(null);
    // Un grupo de «Para atender»: deja solo los tickets que esperan eso.
    const [pendiente, setPendiente] = useState<string | null>(null);
    const [buscar, setBuscar] = useState('');
    const [salida, setSalida] = useState<RangoSalida>(SIN_RANGO);
    const [dialogo, setDialogo] = useState<Dialogo>(null);
    const [abiertaId, setAbiertaId] = useState<number | null>(null);

    setLayoutProps({
        breadcrumbs: [{ title: 'Programación', href: vueltas.index().url }],
    });

    // Cada 15 segundos se pregunta solo por la firma (una consulta liviana).
    // El tablero entero —que pesa y repinta todas las tarjetas— se vuelve a
    // pedir únicamente cuando la firma cambió: lo que otras áreas registran
    // (GR asignadas, OK de taller, llegadas) se ve igual sin recargar.
    usePoll(15_000, { only: ['firmaTablero', 'guiasPorAsignar'] });

    const pintado = useRef({ firma: firmaTablero, tablero });

    useEffect(() => {
        const anterior = pintado.current;
        pintado.current = { firma: firmaTablero, tablero };

        // Firma nueva con el tablero de antes: falta traerlo. Si llegaron
        // juntos (una visita completa), ya está al día.
        if (anterior.firma !== firmaTablero && anterior.tablero === tablero) {
            router.reload({ only: ['tablero'] });
        }
    }, [firmaTablero, tablero]);

    const filtradas = useMemo(
        () => filtrar(tablero, buscar, salida),
        [buscar, salida, tablero],
    );
    const deClase = (vuelta: TarjetaVuelta, buscada: ClaseCarga) =>
        clasesDeTicket([...vuelta.ida, ...vuelta.regreso]).includes(buscada);
    const deLaClase = filtradas.filter(
        (vuelta) => clase === null || deClase(vuelta, clase),
    );
    const visibles = deLaClase.filter(
        (vuelta) =>
            (etapa === null || vuelta.etapa === etapa) &&
            (pendiente === null || pendienteDe(vuelta) === pendiente),
    );

    // Se busca por id en lo último que llegó: si el ticket cambia con el
    // panel abierto (llega una GR), se ve al día.
    const abierta = tablero.find((vuelta) => vuelta.id === abiertaId) ?? null;

    const editar = (vuelta: Vuelta) => setDialogo({ vuelta });

    return (
        <div className="flex h-full flex-1 flex-col gap-5 p-4 md:p-6">
            <Head title="Programación" />

            <EncabezadoPantalla
                titulo="Programación"
                descripcion="Cada viaje es un ticket: aquí se programa y se ve qué le falta a cada uno."
                icono={CalendarCheck}
                acciones={
                    <>
                        <div className="relative flex-1 sm:w-64 sm:flex-none">
                            <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={buscar}
                                onChange={(evento) =>
                                    setBuscar(evento.target.value)
                                }
                                placeholder="Placa, ticket o conductor"
                                className="pl-8"
                            />
                        </div>
                        <Button variant="outline" asChild>
                            <Link href={guiasRutas.index().url}>
                                <FileStack className="size-4" />
                                <span className="max-sm:hidden">
                                    GR por asignar
                                </span>
                                {guiasPorAsignar > 0 && (
                                    <span className="rounded-full bg-foreground px-1.5 text-xs font-semibold text-background tabular-nums">
                                        {guiasPorAsignar}
                                    </span>
                                )}
                            </Link>
                        </Button>
                        {puede('programacion.configurar') && (
                            <Button variant="outline" size="icon" asChild>
                                <Link
                                    href={configuracion.index().url}
                                    aria-label="Configurar la programación"
                                >
                                    <Settings className="size-4" />
                                </Link>
                            </Button>
                        )}
                        {puede('programacion.crear') && (
                            <Button
                                onClick={() => setDialogo({ vuelta: null })}
                            >
                                <CalendarPlus className="size-4" />
                                <span className="max-sm:hidden">
                                    Nuevo ticket
                                </span>
                            </Button>
                        )}
                    </>
                }
            />

            <ParaAtender
                vueltas={deLaClase}
                guiasPorAsignar={guiasPorAsignar}
                filtro={pendiente}
                onFiltrar={(clave) => {
                    setPendiente(clave);
                    setEtapa(null);
                }}
            />

            {/* Dos renglones siempre: las etapas arriba y los filtros abajo.
                En uno solo no caben y se montaban unos sobre otros. */}
            <div className="flex flex-col gap-3">
                {/* Las etapas como pestañas, igual que la ida y la vuelta de
                    abastecimiento. */}
                <Segmentado
                    aria-label="Etapa del ticket"
                    className="max-md:-mx-4 max-md:max-w-none max-md:px-4"
                    valor={etapa ?? 'todos'}
                    onCambiar={(valor) => {
                        setEtapa(valor === 'todos' ? null : valor);
                        setPendiente(null);
                    }}
                    opciones={[
                        {
                            valor: 'todos' as const,
                            etiqueta: 'Todos',
                            cuenta: deLaClase.length,
                        },
                        ...ETAPAS.map((opcion) => ({
                            valor: opcion.etapa,
                            etiqueta: opcion.titulo,
                            punto: opcion.punto,
                            cuenta: deLaClase.filter(
                                (vuelta) => vuelta.etapa === opcion.etapa,
                            ).length,
                        })),
                    ]}
                />

                <div className="flex flex-wrap items-center gap-2">
                    <FiltroSalida rango={salida} onCambiar={setSalida} />
                    {/* Mina o particular: un ticket con las dos cuenta en
                        las dos. Se combina con la etapa. */}
                    {CLASES.map((opcion) => {
                        const activa = clase === opcion.clase;

                        return (
                            <ChipFiltro
                                key={opcion.clase}
                                activo={activa}
                                onClick={() =>
                                    setClase(activa ? null : opcion.clase)
                                }
                                data-filtro-clase={opcion.clase}
                            >
                                {opcion.titulo} ·{' '}
                                {
                                    filtradas.filter((vuelta) =>
                                        deClase(vuelta, opcion.clase),
                                    ).length
                                }
                            </ChipFiltro>
                        );
                    })}
                    <Segmentado
                        aria-label="Cómo se ve"
                        variante="suave"
                        className="max-md:hidden lg:ml-auto"
                        valor={vista}
                        onCambiar={setVista}
                        opciones={VISTAS}
                    />
                </div>
            </div>

            {pendiente !== null && (
                <p className="-mb-2 flex items-center gap-2 text-sm text-muted-foreground">
                    Solo los de «Para atender» que elegiste.
                    <button
                        type="button"
                        onClick={() => setPendiente(null)}
                        className="font-medium text-primary hover:underline"
                    >
                        Ver todos
                    </button>
                </p>
            )}

            {vista === 'gantt' ? (
                <GanttVueltas
                    vueltas={visibles}
                    onAbrir={(vuelta) => setAbiertaId(vuelta.id)}
                />
            ) : (
                <ListaProgramacion
                    vueltas={visibles}
                    onAbrir={(vuelta) => setAbiertaId(vuelta.id)}
                    onEditar={editar}
                />
            )}

            <DetalleVuelta
                vuelta={abierta}
                onCerrar={() => setAbiertaId(null)}
                onEditar={editar}
            />

            {dialogo && (
                <ProgramarVueltaDialog
                    key={dialogo.vuelta?.id ?? 'nueva'}
                    open
                    onOpenChange={(abierto) => !abierto && setDialogo(null)}
                    vuelta={dialogo.vuelta}
                    fechaInicial={fecha}
                    opciones={opciones}
                />
            )}
        </div>
    );
}
