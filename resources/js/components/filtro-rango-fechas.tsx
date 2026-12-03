import { CalendarRange, ChevronLeft, ChevronRight, X } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { useIsMobile } from '@/hooks/use-mobile';
import { cn } from '@/lib/utils';
import type { EnumOption } from '@/types/fleet';

/** Lo que el filtro devuelve: un rango de días o un mes entero, nunca los dos. */
export type RangoDeFechas = {
    desde: string | null;
    hasta: string | null;
    mes: string | null;
};

type Props = {
    /** `YYYY-MM-DD`. */
    desde: string | null;
    hasta: string | null;
    /** `YYYY-MM`. Un mes entero elegido de los atajos; excluye al rango. */
    mes?: string | null;
    /** Los meses que se ofrecen como atajo, tal como los manda el servidor. */
    meses?: EnumOption[];
    onCambio: (rango: RangoDeFechas) => void;
    etiqueta?: string;
};

type Mes = { anio: number; mes: number };

const MESES = [
    'Enero',
    'Febrero',
    'Marzo',
    'Abril',
    'Mayo',
    'Junio',
    'Julio',
    'Agosto',
    'Septiembre',
    'Octubre',
    'Noviembre',
    'Diciembre',
];

/** La semana empieza en lunes, como en cualquier calendario de acá. */
const DIAS = ['L', 'M', 'M', 'J', 'V', 'S', 'D'];

const dosCifras = (numero: number) => String(numero).padStart(2, '0');

/**
 * Las fechas viajan como texto `YYYY-MM-DD` y así se comparan: ordenadas como
 * texto quedan ordenadas como fechas, y no hay zona horaria que las corra un
 * día al pasarlas por `Date`.
 */
const aTexto = (anio: number, mes: number, dia: number) =>
    `${anio}-${dosCifras(mes + 1)}-${dosCifras(dia)}`;

const deFecha = (fecha: Date) =>
    aTexto(fecha.getFullYear(), fecha.getMonth(), fecha.getDate());

const mesDe = (texto: string): Mes => ({
    anio: Number(texto.slice(0, 4)),
    mes: Number(texto.slice(5, 7)) - 1,
});

const correr = ({ anio, mes }: Mes, cuanto: number): Mes => {
    const fecha = new Date(anio, mes + cuanto, 1);

    return { anio: fecha.getFullYear(), mes: fecha.getMonth() };
};

const diasDelMes = ({ anio, mes }: Mes) => new Date(anio, mes + 1, 0).getDate();

/** `3 nov`, y con el año cuando hace falta para no confundir. */
const corta = (texto: string, conAnio: boolean) => {
    const { anio, mes } = mesDe(texto);
    const dia = Number(texto.slice(8, 10));
    const abreviado = MESES[mes].slice(0, 3).toLowerCase();

    return conAnio ? `${dia} ${abreviado} ${anio}` : `${dia} ${abreviado}`;
};

const hace = (dias: number) => {
    const fecha = new Date();
    fecha.setDate(fecha.getDate() - dias);

    return deFecha(fecha);
};

/** Lo que dice el botón con el filtro puesto. */
function resumir(
    desde: string | null,
    hasta: string | null,
    mes: string | null,
): string | null {
    if (mes) {
        const elegido = mesDe(mes);

        return `${MESES[elegido.mes]} ${elegido.anio}`;
    }

    if (desde && hasta) {
        if (desde === hasta) {
            return corta(desde, true);
        }

        const mismoAnio = desde.slice(0, 4) === hasta.slice(0, 4);

        return `${corta(desde, !mismoAnio)} – ${corta(hasta, true)}`;
    }

    if (desde) {
        return `Desde ${corta(desde, true)}`;
    }

    if (hasta) {
        return `Hasta ${corta(hasta, true)}`;
    }

    return null;
}

/**
 * El filtro de fechas en una sola pieza: se abre un calendario, se marca el
 * primer día y después el último, como al elegir ida y vuelta de un vuelo. En
 * vez de dos campos sueltos —que dejaban a medias el rango y obligaban a
 * escribir la fecha con el teclado—, el rango se ve pintado mientras se elige.
 *
 * A la izquierda van los atajos de siempre: hoy, la última semana y los meses
 * enteros, que es como se trabaja la facturación.
 */
export function FiltroRangoFechas({
    desde,
    hasta,
    mes = null,
    meses,
    onCambio,
    etiqueta = 'Fechas',
}: Props) {
    const esMovil = useIsMobile();
    const [abierto, setAbierto] = useState(false);
    // Lo que se va marcando en el calendario antes de aplicarlo: con solo el
    // primer día puesto todavía no hay rango que mandar al servidor.
    const [inicio, setInicio] = useState<string | null>(null);
    const [encima, setEncima] = useState<string | null>(null);
    const [vista, setVista] = useState<Mes>(() => mesDe(deFecha(new Date())));

    const hoy = deFecha(new Date());
    const mesesALaVista = esMovil ? 1 : 2;

    // Un mes entero se pinta como el rango de sus días.
    const [aplicadoDesde, aplicadoHasta] = mes
        ? [
              aTexto(mesDe(mes).anio, mesDe(mes).mes, 1),
              aTexto(mesDe(mes).anio, mesDe(mes).mes, diasDelMes(mesDe(mes))),
          ]
        : [desde, hasta];

    const resumen = resumir(desde, hasta, mes);

    const abrir = (abrirlo: boolean) => {
        if (abrirlo) {
            // La cobranza mira hacia atrás: el mes del rango queda a la
            // derecha y el anterior a la izquierda, no el siguiente.
            const ancla = mesDe(aplicadoHasta ?? aplicadoDesde ?? hoy);

            setVista(correr(ancla, 1 - mesesALaVista));
            setInicio(null);
            setEncima(null);
        }

        setAbierto(abrirlo);
    };

    const aplicar = (rango: RangoDeFechas) => {
        onCambio(rango);
        setAbierto(false);
    };

    const marcar = (dia: string) => {
        if (inicio === null) {
            setInicio(dia);

            return;
        }

        // Marcados al revés también vale: se ordenan solos.
        const [primero, ultimo] = dia < inicio ? [dia, inicio] : [inicio, dia];

        aplicar({ desde: primero, hasta: ultimo, mes: null });
    };

    // Mientras se elige, el rango pintado es el que quedaría al soltar el
    // clic sobre el día que está bajo el cursor.
    const [pintadoDesde, pintadoHasta] =
        inicio === null
            ? [aplicadoDesde, aplicadoHasta]
            : encima === null
              ? [inicio, inicio]
              : encima < inicio
                ? [encima, inicio]
                : [inicio, encima];

    const atajos: { texto: string; rango: RangoDeFechas; activo: boolean }[] = [
        {
            texto: 'Hoy',
            rango: { desde: hoy, hasta: hoy, mes: null },
            activo: desde === hoy && hasta === hoy,
        },
        {
            texto: 'Últimos 7 días',
            rango: { desde: hace(6), hasta: hoy, mes: null },
            activo: desde === hace(6) && hasta === hoy,
        },
        {
            texto: 'Últimos 30 días',
            rango: { desde: hace(29), hasta: hoy, mes: null },
            activo: desde === hace(29) && hasta === hoy,
        },
    ];

    return (
        <Popover open={abierto} onOpenChange={abrir}>
            <PopoverTrigger asChild>
                <button
                    type="button"
                    aria-label={resumen ? `${etiqueta}: ${resumen}` : etiqueta}
                    className={cn(
                        'flex h-9 w-full items-center gap-2 rounded-md border border-input bg-transparent px-3 py-2 text-sm whitespace-nowrap shadow-xs transition-[color,box-shadow] outline-none hover:bg-accent/40 focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 sm:w-auto sm:min-w-36',
                        resumen && 'border-primary/60 bg-accent/40',
                    )}
                >
                    <CalendarRange className="size-4 shrink-0 opacity-60" />
                    <span
                        className={cn(
                            'flex-1 text-left',
                            !resumen && 'text-muted-foreground',
                        )}
                    >
                        {resumen ?? etiqueta}
                    </span>
                </button>
            </PopoverTrigger>

            <PopoverContent
                align="end"
                className="flex w-auto max-w-[calc(100vw-1rem)] flex-col p-0 md:flex-row"
            >
                <div
                    className="flex gap-1 overflow-x-auto border-b p-2 md:max-h-80 md:w-40 md:flex-col md:overflow-x-visible md:overflow-y-auto md:border-b-0"
                    role="group"
                    aria-label="Atajos de fecha"
                >
                    {atajos.map((atajo) => (
                        <Atajo
                            key={atajo.texto}
                            activo={atajo.activo}
                            onClick={() => aplicar(atajo.rango)}
                        >
                            {atajo.texto}
                        </Atajo>
                    ))}

                    {meses && meses.length > 0 && (
                        <>
                            <p className="hidden px-2 pt-2 pb-0.5 text-[11px] font-medium tracking-wide text-muted-foreground uppercase md:block">
                                Mes completo
                            </p>
                            {meses.map((opcion) => (
                                <Atajo
                                    key={opcion.value}
                                    activo={mes === opcion.value}
                                    onClick={() =>
                                        aplicar({
                                            desde: null,
                                            hasta: null,
                                            mes: opcion.value,
                                        })
                                    }
                                >
                                    {opcion.label}
                                </Atajo>
                            ))}
                        </>
                    )}
                </div>

                <div className="flex flex-col gap-3 p-3 md:border-l">
                    <div className="grid grid-cols-2 gap-2">
                        <Extremo
                            titulo="Desde"
                            fecha={pintadoDesde}
                            esperando={inicio === null}
                        />
                        <Extremo
                            titulo="Hasta"
                            fecha={
                                inicio !== null && !encima ? null : pintadoHasta
                            }
                            esperando={inicio !== null}
                        />
                    </div>

                    <div className="relative flex justify-center gap-6">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="absolute top-0 left-0 size-7"
                            aria-label="Mes anterior"
                            onClick={() => setVista(correr(vista, -1))}
                        >
                            <ChevronLeft className="size-4" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="absolute top-0 right-0 size-7"
                            aria-label="Mes siguiente"
                            onClick={() => setVista(correr(vista, 1))}
                        >
                            <ChevronRight className="size-4" />
                        </Button>

                        {Array.from({ length: mesesALaVista }, (_, indice) => (
                            <CalendarioDelMes
                                key={indice}
                                mes={correr(vista, indice)}
                                hoy={hoy}
                                desde={pintadoDesde}
                                hasta={pintadoHasta}
                                onDia={marcar}
                                onEncima={
                                    inicio === null ? undefined : setEncima
                                }
                            />
                        ))}
                    </div>

                    <div className="flex items-center justify-between gap-2 border-t pt-2">
                        <p className="text-xs text-muted-foreground">
                            {inicio === null
                                ? 'Marca el primer día del rango.'
                                : 'Ahora marca el último día.'}
                        </p>
                        {resumen && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="h-7 text-muted-foreground"
                                onClick={() =>
                                    aplicar({
                                        desde: null,
                                        hasta: null,
                                        mes: null,
                                    })
                                }
                            >
                                <X className="size-3.5" />
                                Quitar fechas
                            </Button>
                        )}
                    </div>
                </div>
            </PopoverContent>
        </Popover>
    );
}

function Atajo({
    activo,
    onClick,
    children,
}: {
    activo: boolean;
    onClick: () => void;
    children: React.ReactNode;
}) {
    return (
        <button
            type="button"
            aria-pressed={activo}
            onClick={onClick}
            className={cn(
                'shrink-0 rounded-md px-2 py-1.5 text-left text-sm whitespace-nowrap hover:bg-accent',
                activo && 'bg-accent font-medium text-accent-foreground',
            )}
        >
            {children}
        </button>
    );
}

/** Uno de los dos extremos del rango, como las casillas de ida y vuelta. */
function Extremo({
    titulo,
    fecha,
    esperando,
}: {
    titulo: string;
    fecha: string | null;
    /** Es el que se marca con el próximo clic. */
    esperando: boolean;
}) {
    return (
        <div
            className={cn(
                'rounded-md border px-2.5 py-1.5',
                esperando && 'border-primary ring-1 ring-primary/30',
            )}
        >
            <p className="text-[11px] text-muted-foreground">{titulo}</p>
            <p
                className={cn(
                    'text-sm font-medium tabular-nums',
                    !fecha && 'font-normal text-muted-foreground',
                )}
            >
                {fecha ? corta(fecha, true) : 'Elegir'}
            </p>
        </div>
    );
}

function CalendarioDelMes({
    mes,
    hoy,
    desde,
    hasta,
    onDia,
    onEncima,
}: {
    mes: Mes;
    hoy: string;
    desde: string | null;
    hasta: string | null;
    onDia: (dia: string) => void;
    onEncima?: (dia: string | null) => void;
}) {
    // Cuántas casillas vacías van antes del 1 para que caiga en su día.
    const corrimiento = (new Date(mes.anio, mes.mes, 1).getDay() + 6) % 7;
    const dias = Array.from({ length: diasDelMes(mes) }, (_, indice) =>
        aTexto(mes.anio, mes.mes, indice + 1),
    );

    return (
        <div className="w-63">
            <p className="flex h-7 items-center justify-center text-sm font-medium">
                {MESES[mes.mes]} {mes.anio}
            </p>

            <div className="mt-1 grid grid-cols-7 text-center text-[11px] text-muted-foreground">
                {DIAS.map((dia, indice) => (
                    <span key={indice} className="py-1">
                        {dia}
                    </span>
                ))}
            </div>

            <div
                className="grid grid-cols-7 gap-y-0.5"
                onMouseLeave={() => onEncima?.(null)}
            >
                {Array.from({ length: corrimiento }, (_, indice) => (
                    <span key={`vacio-${indice}`} />
                ))}

                {dias.map((dia) => {
                    const esDesde = dia === desde;
                    const esHasta = dia === (hasta ?? desde);
                    const dentro =
                        desde !== null &&
                        hasta !== null &&
                        dia > desde &&
                        dia < hasta;
                    const conRango =
                        desde !== null && hasta !== null && desde !== hasta;

                    return (
                        // La franja del rango va en la casilla y el círculo
                        // del extremo en el botón: así la franja corre pareja
                        // de un día al otro sin huecos entre casillas.
                        <span
                            key={dia}
                            className={cn(
                                'flex justify-center',
                                dentro && 'bg-primary/10',
                                conRango &&
                                    esDesde &&
                                    'rounded-l-md bg-linear-to-r from-transparent from-50% to-primary/10 to-50%',
                                conRango &&
                                    esHasta &&
                                    'rounded-r-md bg-linear-to-l from-transparent from-50% to-primary/10 to-50%',
                            )}
                        >
                            <button
                                type="button"
                                data-dia={dia}
                                aria-label={`${Number(dia.slice(8))} de ${MESES[mes.mes].toLowerCase()} de ${mes.anio}`}
                                aria-pressed={esDesde || esHasta}
                                onClick={() => onDia(dia)}
                                onMouseEnter={() => onEncima?.(dia)}
                                onFocus={() => onEncima?.(dia)}
                                className={cn(
                                    'grid size-9 place-items-center rounded-md text-sm tabular-nums outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring',
                                    dia === hoy &&
                                        'font-semibold text-primary underline underline-offset-4',
                                    (esDesde || esHasta) &&
                                        'bg-primary text-primary-foreground no-underline hover:bg-primary',
                                )}
                            >
                                {Number(dia.slice(8))}
                            </button>
                        </span>
                    );
                })}
            </div>
        </div>
    );
}
