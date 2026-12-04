import type { StatusTone } from '@/components/ui/status-badge';

/** En qué va la plata de un pedido de compra o de un vale de gasto. */
export type EstadoEgreso =
    | 'por_aprobar'
    | 'por_pagar'
    | 'pago_parcial'
    | 'pagado'
    | 'rechazado'
    | 'anulado';

/** Los grupos del filtro de estado. */
export type GrupoEgreso = 'por_aprobar' | 'por_pagar' | 'pagado' | 'sin_efecto';

export const TONO_EGRESO: Record<EstadoEgreso, StatusTone> = {
    por_aprobar: 'warning',
    por_pagar: 'info',
    pago_parcial: 'info',
    pagado: 'success',
    rechazado: 'neutral',
    anulado: 'neutral',
};

/** Un pedido de compra o un vale de gasto, en la misma forma. */
export type Egreso = {
    clave: string;
    id: number;
    tipo: 'compra' | 'gasto';
    tipo_label: string;
    numero: string;
    /** El día en que se pidió, `YYYY-MM-DD`. */
    fecha: string | null;
    /** El proveedor del pedido o el beneficiario del vale. */
    a_quien: string;
    ruc: string | null;
    proveedor_id: number | null;
    concepto: string;
    area: string | null;
    area_label: string | null;
    pidio: string | null;
    moneda: string;
    simbolo: string;
    total: number;
    pagado: number;
    por_pagar: number;
    estado: EstadoEgreso;
    estado_label: string;
    grupo: GrupoEgreso;
    vence_el: string | null;
    vencido: boolean;
    ultimo_pago: string | null;
    url: string;
};

/** Lo pedido, lo pagado y lo que se debe en una moneda. */
export type TotalDeMoneda = {
    moneda: string;
    simbolo: string;
    pedido: number;
    por_aprobar: number;
    pagado: number;
    por_pagar: number;
};

/** Lo comprado a un proveedor, lo pagado y lo que se le debe, en una moneda. */
export type MontosDeProveedor = {
    moneda: string;
    simbolo: string;
    comprado: number;
    pagado: number;
    por_pagar: number;
};

/** Un pago hecho al proveedor por un pedido de compra o un vale de gasto. */
export type PagoAProveedor = {
    id: string;
    fecha: string | null;
    pedido: string;
    pedido_url: string;
    simbolo: string;
    monto: number;
    medio: string | null;
    cuenta: string | null;
    numero_operacion: string | null;
    voucher_url: string | null;
    anoto: string | null;
};

/** Un artículo o servicio que se le compra al proveedor. */
export type CompradoAlProveedor = {
    clave: string;
    articulo_id: number | null;
    codigo: string | null;
    nombre: string;
    es_servicio: boolean;
    unidad: string;
    /** En cuántos pedidos se le pidió. */
    veces: number;
    cantidad: number;
    simbolo: string;
    ultimo_precio: number;
    ultima_fecha: string | null;
    ultimo_pedido: string;
    /** El precio de la vez anterior, si hubo y fue en la misma moneda. */
    precio_anterior: number | null;
};

export type CotizacionDeProveedor = {
    id: number;
    nombre: string;
    pedido: string;
    pedido_url: string;
    fecha: string | null;
    url: string;
};

/**
 * Todo lo que se sabe de un proveedor por sus pedidos de compra y por los
 * vales de gasto que llevan su RUC.
 */
export type ComprasAlProveedor = {
    resumen: {
        /** Los pedidos y vales aprobados y sin anular. */
        documentos: number;
        por_aprobar: number;
        vencidos: number;
        primero: string | null;
        ultimo: string | null;
        ultimo_pago: string | null;
        montos: MontosDeProveedor[];
    };
    documentos: Egreso[];
    pagos: PagoAProveedor[];
    articulos: CompradoAlProveedor[];
    cotizaciones: CotizacionDeProveedor[];
};
