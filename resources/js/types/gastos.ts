import type { RebajaAcordada } from '@/components/rebaja-acordada';
import type { StatusTone } from '@/components/ui/status-badge';

export type EstadoValeGasto =
    | 'solicitado'
    | 'aprobado'
    | 'pagado'
    | 'rechazado'
    | 'anulado';

export const TONO_VALE_GASTO: Record<EstadoValeGasto, StatusTone> = {
    solicitado: 'warning',
    aprobado: 'info',
    pagado: 'success',
    rechazado: 'danger',
    anulado: 'neutral',
};

/** Lo que se ve de un vale en el listado. */
export type ValeGastoCabecera = {
    id: number;
    numero: string;
    estado: EstadoValeGasto;
    estado_label: string;
    area: string;
    categoria: string;
    concepto: string;
    monto: number;
    beneficiario: string;
    /** Quien factura, si el vale lleva su RUC: con él suma al historial del proveedor. */
    proveedor: { id: number; nombre: string; ruc: string | null } | null;
    /** «Tracto VEP-897», «Carreta BCX-988», «Conductor Juan Pérez»; vacío si es general del área. */
    destinos: string[];
    solicitado_por: string | null;
    solicitado: string | null;
};

export type ValeGastoDetalle = ValeGastoCabecera & {
    motivo: string;
    aprobado_por: string | null;
    aprobado_at: string | null;
    rechazado_por: string | null;
    rechazado_at: string | null;
    motivo_rechazo: string | null;
    anulado_por: string | null;
    anulado_at: string | null;
    motivo_anulacion: string | null;
    sustento: { id: number; nombre: string; url: string }[];
    /** Cómo se pagó; null mientras no se anote el pago. */
    pago: {
        fecha: string | null;
        medio: string | null;
        numero_operacion: string | null;
        voucher: string | null;
        por: string | null;
        at: string | null;
    } | null;
    /** La hoja del vale con su QR; null si todavía no está aprobado. */
    pdf: string | null;
    /** Lo cotizado y la rebaja que dio el proveedor; null si no hubo. */
    rebaja: RebajaAcordada | null;
};

export type CategoriaGasto = { id: number; nombre: string };

export type CategoriaGastoAdministrada = CategoriaGasto & {
    activa: boolean;
    /** Cuántos vales la usan. */
    vales: number;
};
