import { index } from '@/actions/App/Http/Controllers/ViajeController';
import { useFiltros } from '@/hooks/use-filtros';

export type FiltrosViaje = {
    buscar: string | null;
    cliente: string | null;
    destino_ciudad: string | null;
    tipo_carga: string | null;
    /** `YYYY-MM-DD`: el periodo es el de emisión de la GR. */
    desde: string | null;
    hasta: string | null;
    /** `YYYY-MM`. Un mes entero; excluye al rango. */
    mes: string | null;
};

export function useViajeFiltros(filtros: FiltrosViaje) {
    return useFiltros(filtros, index().url, {
        conservar: ['tiposCarga', 'clientes', 'ciudadesDestino', 'meses'],
    });
}
