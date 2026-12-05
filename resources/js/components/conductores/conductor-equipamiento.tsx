import { Link } from '@inertiajs/react';
import { FileDown, PackageCheck } from 'lucide-react';
import { acta } from '@/actions/App/Http/Controllers/ActaEquipamientoController';
import { show } from '@/actions/App/Http/Controllers/EquipamientoCarretaController';
import { formatearFecha, formatearPlaca } from '@/lib/format';
import type { EquipamientoDeConductor } from '@/types/equipamiento';

/**
 * El equipamiento del conductor: la unidad que tiene a cargo, el acta con la
 * que la recibió y lo que no apareció cuando entregó una. No se le descuenta
 * nada desde acá: solo queda anotado a su nombre.
 */
export function ConductorEquipamiento({
    equipamiento,
}: {
    equipamiento: EquipamientoDeConductor;
}) {
    const { unidad, ultima_entrega: entrega, faltantes } = equipamiento;

    if (!unidad && !entrega && faltantes.length === 0) {
        return null;
    }

    return (
        <section className="rounded-xl border border-border bg-card">
            <div className="border-b p-4">
                <h2 className="flex items-center gap-2 text-sm font-semibold">
                    <PackageCheck className="size-4 text-muted-foreground" />
                    Equipamiento a su cargo
                </h2>
            </div>

            <div className="flex flex-col gap-3 p-4 text-sm">
                {unidad ? (
                    <p>
                        Tiene la unidad{' '}
                        <Link
                            href={show(unidad.tracto_id).url}
                            className="font-semibold underline-offset-2 hover:underline"
                        >
                            {formatearPlaca(unidad.tracto)}
                            {unidad.carreta &&
                                ` + ${formatearPlaca(unidad.carreta)}`}
                        </Link>{' '}
                        <span className="text-muted-foreground">
                            desde el {formatearFecha(unidad.desde)}
                        </span>
                    </p>
                ) : (
                    <p className="text-muted-foreground">
                        Hoy no tiene ninguna unidad a cargo.
                    </p>
                )}

                {entrega && (
                    <a
                        href={acta(entrega.conteo_id).url}
                        className="flex items-center gap-2 text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                    >
                        <FileDown className="size-4 shrink-0" />
                        Acta del {formatearFecha(entrega.fecha)} ·{' '}
                        {formatearPlaca(entrega.unidad)}
                    </a>
                )}

                {faltantes.length > 0 && (
                    <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3">
                        <p className="font-medium">
                            No apareció cuando entregó
                        </p>
                        <ul className="mt-1.5 flex flex-col gap-1 text-muted-foreground">
                            {faltantes.map((faltante, indice) => (
                                <li key={indice}>
                                    <span className="font-medium text-foreground">
                                        {faltante.cantidad} de {faltante.item}
                                    </span>{' '}
                                    · {formatearPlaca(faltante.unidad)} ·{' '}
                                    {formatearFecha(faltante.fecha)}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
        </section>
    );
}
