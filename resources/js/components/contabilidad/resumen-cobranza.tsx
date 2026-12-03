import { ArrowRight } from 'lucide-react';
import { cn } from '@/lib/utils';
import type {
    ResumenCobranza as Resumen,
    ResumenMoneda,
} from '@/types/contabilidad';

/**
 * Lo que el contador viene a ver: cuánto falta cobrar, en sus dos partes
 * —el neto, que entra a las cuentas de la empresa, y la detracción, que va al
 * Banco de la Nación—. Va arriba y separado por moneda —sumar soles con dólares da un número que no significa nada— y
 * responde a los filtros, para que «por cobrar de Minsur» sea una lectura y no
 * una cuenta a mano.
 *
 * Son dos cuadros porque son dos trabajos: a la izquierda la plata, con cada
 * moneda en su fila y las cifras alineadas en columnas; a la derecha lo que
 * todavía hay que hacer, que se toca para filtrar la tabla.
 */
export function ResumenCobranza({
    resumen,
    mesActivo,
    onMes,
    onSinEntidad,
}: {
    resumen: Resumen;
    /** El mes por el que ya está filtrada la tabla, si lo está. */
    mesActivo: string | null;
    onMes: (mes: string) => void;
    onSinEntidad: () => void;
}) {
    // La detracción por cobrar va solo en soles. Las columnas se deciden
    // mirando todas las monedas, para que las filas queden alineadas.
    const conDetraccionPorCobrar = resumen.montos.some(
        (monto) => monto.moneda === 'PEN' && monto.detraccion_por_cobrar > 0,
    );
    const conDetraccionPorDepositar = resumen.montos.some(
        (monto) => monto.detraccion_por_depositar > 0,
    );
    const columnas =
        2 + Number(conDetraccionPorCobrar) + Number(conDetraccionPorDepositar);

    return (
        <section
            aria-label="Resumen de la cobranza"
            className="grid gap-3 xl:grid-cols-[auto_minmax(0,1fr)]"
        >
            <div className="rounded-xl border bg-card p-4">
                <TituloDeCuadro>Por cobrar y cobrado</TituloDeCuadro>

                {resumen.montos.length === 0 && (
                    <p className="mt-2 text-sm text-muted-foreground">
                        No hay facturas bajo este filtro.
                    </p>
                )}

                <div className="mt-2 divide-y">
                    {resumen.montos.map((monto) => (
                        <dl
                            key={monto.moneda}
                            className={cn(
                                'grid grid-cols-2 gap-x-6 gap-y-3 py-3 first:pt-0 last:pb-0 sm:gap-x-10',
                                columnas === 2 && 'sm:grid-cols-2',
                                columnas === 3 && 'sm:grid-cols-3',
                                columnas === 4 && 'sm:grid-cols-4',
                            )}
                        >
                            <Cifra
                                etiqueta={`Neto por cobrar (${monto.moneda})`}
                                monto={monto}
                                valor={monto.por_cobrar}
                                color="text-amber-700 dark:text-amber-500"
                            />
                            {/* Va aparte del neto porque entra por otro lado:
                                el cliente la deposita en el Banco de la
                                Nación, y siempre en soles. */}
                            {conDetraccionPorCobrar && (
                                <Cifra
                                    etiqueta="Detracción por cobrar"
                                    monto={monto}
                                    valor={
                                        monto.moneda === 'PEN'
                                            ? monto.detraccion_por_cobrar
                                            : 0
                                    }
                                    color="text-sky-700 dark:text-sky-400"
                                    opcional
                                />
                            )}
                            {/* No es plata por cobrar: es de Paty, que la
                                deposita por los clientes que le pagan el
                                total. */}
                            {conDetraccionPorDepositar && (
                                <Cifra
                                    etiqueta="Detracción que deposita Paty"
                                    monto={monto}
                                    valor={monto.detraccion_por_depositar}
                                    color="text-violet-700 dark:text-violet-400"
                                    opcional
                                />
                            )}
                            <Cifra
                                etiqueta="Cobrado"
                                monto={monto}
                                valor={monto.cobrado}
                                color="text-emerald-700 dark:text-emerald-400"
                            />
                        </dl>
                    ))}
                </div>

                {/* Una factura con GR dentro y fuera del filtro entra solo
                    por la parte de las de adentro: se avisa para que el total
                    no se lea como la suma exacta de esas facturas. */}
                {resumen.repartidas > 0 && (
                    <p className="mt-3 border-t pt-2 text-xs text-muted-foreground">
                        Incluye solo una parte de {resumen.repartidas}{' '}
                        {resumen.repartidas === 1
                            ? 'factura que también cobra'
                            : 'facturas que también cobran'}{' '}
                        GR fuera de este filtro: su monto se repartió por GR.
                    </p>
                )}
            </div>

            <div className="flex flex-col gap-3 rounded-xl border bg-card p-4">
                <div>
                    <TituloDeCuadro>Por facturar</TituloDeCuadro>
                    <PorFacturar
                        meses={resumen.por_facturar}
                        mesActivo={mesActivo}
                        onMes={onMes}
                    />
                </div>

                {(resumen.sin_entidad > 0 || resumen.sin_monto > 0) && (
                    <div className="flex flex-wrap gap-2 border-t pt-3">
                        {/* Cobradas sin entidad: mientras no digan si
                            entraron por un banco o en efectivo, no se pueden
                            cruzar con el estado de cuenta. El aviso filtra la
                            tabla por ellas. */}
                        {resumen.sin_entidad > 0 && (
                            <button
                                type="button"
                                onClick={onSinEntidad}
                                title="Ver las facturas cobradas sin entidad"
                                className="flex items-center gap-1.5 rounded-md bg-amber-50 px-2.5 py-1.5 text-left text-sm text-amber-900 hover:bg-amber-100 dark:bg-amber-500/10 dark:text-amber-300 dark:hover:bg-amber-500/20"
                            >
                                <span className="font-semibold tabular-nums">
                                    {resumen.sin_entidad}
                                </span>
                                {resumen.sin_entidad === 1
                                    ? 'cobrada sin entidad'
                                    : 'cobradas sin entidad'}
                                <ArrowRight className="size-3.5" />
                            </button>
                        )}

                        {/* Una factura sin monto suma cero y desaparecería
                            del total sin que nadie lo note. */}
                        {resumen.sin_monto > 0 && (
                            <p className="rounded-md bg-amber-50 px-2.5 py-1.5 text-sm text-amber-900 dark:bg-amber-500/10 dark:text-amber-300">
                                <span className="font-semibold tabular-nums">
                                    {resumen.sin_monto}
                                </span>{' '}
                                {resumen.sin_monto === 1
                                    ? 'factura sin monto'
                                    : 'facturas sin monto'}
                            </p>
                        )}
                    </div>
                )}
            </div>
        </section>
    );
}

function TituloDeCuadro({ children }: { children: React.ReactNode }) {
    return (
        <h2 className="text-[11px] font-medium tracking-wide text-muted-foreground uppercase">
            {children}
        </h2>
    );
}

function Cifra({
    etiqueta,
    monto,
    valor,
    color,
    opcional = false,
}: {
    etiqueta: string;
    monto: ResumenMoneda;
    valor: number;
    color: string;
    /** Una cifra que no todas las monedas tienen: en cero deja el hueco. */
    opcional?: boolean;
}) {
    // El hueco mantiene las columnas alineadas entre monedas; en el celular,
    // donde van de a dos, sería solo un espacio en blanco.
    if (opcional && valor <= 0) {
        return <div className="hidden sm:block" aria-hidden />;
    }

    return (
        <div className="min-w-0">
            <dt className="truncate text-xs text-muted-foreground">
                {etiqueta}
            </dt>
            <dd
                className={cn(
                    'text-lg font-semibold whitespace-nowrap tabular-nums sm:text-xl',
                    color,
                )}
            >
                {monto.simbolo}{' '}
                {valor.toLocaleString('es-PE', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2,
                })}
            </dd>
        </div>
    );
}

/**
 * Lo que falta facturar, mes por mes. Un solo número global no dice nada útil
 * cuando arrastra medio año: la pregunta real es cuánto de setiembre queda por
 * facturar, porque ese es el trabajo de la semana.
 *
 * Cada mes es un botón que filtra la tabla por él, que es lo único que se hace
 * después de leer el número. El que ya está puesto queda marcado, y tocarlo
 * otra vez lo quita.
 */
function PorFacturar({
    meses,
    mesActivo,
    onMes,
}: {
    meses: Resumen['por_facturar'];
    mesActivo: string | null;
    onMes: (mes: string) => void;
}) {
    if (meses.length === 0) {
        return (
            <p className="mt-2 text-sm text-muted-foreground">
                No queda nada por facturar.
            </p>
        );
    }

    return (
        <div className="mt-2 flex flex-wrap gap-2">
            {meses.map((mes) => (
                <button
                    key={mes.mes}
                    type="button"
                    aria-pressed={mesActivo === mes.mes}
                    onClick={() => onMes(mes.mes)}
                    title={
                        mesActivo === mes.mes
                            ? `Quitar el filtro de ${mes.label}`
                            : `Filtrar por ${mes.label}`
                    }
                    className={cn(
                        'flex items-baseline gap-1.5 rounded-lg border px-3 py-1 text-left transition hover:bg-accent',
                        mesActivo === mes.mes &&
                            'border-primary bg-accent text-accent-foreground',
                    )}
                >
                    <span className="text-xl font-semibold tabular-nums">
                        {mes.viajes}
                    </span>
                    <span className="text-sm text-muted-foreground">
                        {mes.label.replace(/ \d{4}$/, '')}
                    </span>
                </button>
            ))}
        </div>
    );
}
