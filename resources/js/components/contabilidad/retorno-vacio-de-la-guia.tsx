import { Link } from '@inertiajs/react';
import retornosVacios from '@/actions/App/Http/Controllers/RetornoVacioController';
import { ChipRetornoVacio } from '@/components/viajes/chip-retorno-vacio';
import type { RetornoVacioDeViaje } from '@/types/fleet';

/**
 * En la cobranza, el aviso de que esta GR trae además un retorno vacío por
 * cobrar: la unidad volvió sin carga para llevarla. No se factura acá con
 * el flete sino en su propia lista, todos los retornos juntos.
 */
export function RetornoVacioDeLaGuia({
    retorno,
}: {
    retorno: RetornoVacioDeViaje;
}) {
    return (
        <Link
            href={retornosVacios.index()}
            className="mt-1 flex w-fit flex-col gap-0.5 font-sans"
            title={`Retorno vacío ${retorno.trayecto}: se factura aparte, con los demás retornos`}
        >
            <ChipRetornoVacio />
            <span className="text-[11px] text-violet-800 dark:text-violet-300">
                {retorno.factura ? (
                    <span className="font-mono">{retorno.factura}</span>
                ) : (
                    'por facturar'
                )}
            </span>
        </Link>
    );
}
