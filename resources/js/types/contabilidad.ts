import type { ViajeListItem } from '@/types/fleet';

/**
 * La cobranza. Una factura puede cubrir varios viajes (dos GR de una misma
 * salida, o la factura quincenal de un cliente), así que la misma factura
 * aparece repetida en varias filas de la tabla — `viajes_count` es lo que
 * permite decirlo en pantalla y no leer el monto como si fuera de esa sola fila.
 * A la inversa, un viaje puede tener varias facturas (flete y estadía).
 */
export type FacturaResumen = {
    id: number;
    numero: string;
    fecha_emision: string;
    /**
     * El valor del flete, sin IGV. Null mientras no se cargue: la factura
     * puede registrarse solo con su número.
     */
    monto: number | null;
    /**
     * El cliente paga el total y la detracción la deposita la empresa: el
     * neto es el total y la detracción queda como pendiente de la empresa.
     */
    detraccion_por_empresa: boolean;
    /** IGV, total, detracción y neto: los calcula el backend a partir del valor (o del total). */
    igv: number | null;
    total: number | null;
    detraccion: number | null;
    /** Si la detracción se redondea a soles enteros; Minsur la emite con céntimos. */
    detraccion_redondeada: boolean;
    /** La detracción se escribió a mano: el neto sale de ella. */
    detraccion_manual: boolean;
    /** La impresa en el PDF; null en las cargadas a mano. */
    detraccion_impresa: number | null;
    /** Las cifras son las impresas en el PDF subido: no se recalculan. */
    desde_pdf: boolean;
    /**
     * Lo que el cliente deposita en la cuenta de la empresa: total menos
     * detracción, o el total si la detracción la deposita la empresa.
     */
    neto: number | null;
    /** Lo que ya entró del neto: todo si está pagada, o la suma de sus cobros parciales. */
    cobrado: number;
    /** Lo que falta cobrar del neto. */
    saldo: number;
    /** Cuántos cobros vigentes le pagaron algo. */
    cobros: number;
    /**
     * La fecha, la cuenta y la operación se corrigen en la fila: no tiene
     * cobro todavía, o tiene uno solo que no paga otras facturas.
     */
    cobro_en_la_fila: boolean;
    moneda: string;
    /** `S/` o `$`, ya resuelto en el backend. */
    simbolo: string;
    /** `facturado` | `cobro_parcial` | `falta_detraccion` | `pagado`. */
    estado: string;
    /** Emisión más el plazo de crédito (30 días). */
    fecha_vencimiento: string;
    /** Cuándo entró el neto. Null mientras esté por cobrar. */
    fecha_pago: string | null;
    /**
     * Días pasados del vencimiento: positivo si ya venció, negativo mientras
     * falte. Null si ya se cobró todo.
     */
    dias_vencida: number | null;
    cuenta_bancaria_id: number | null;
    /** Alias de la cuenta por la que entró el neto. Null si aún no se cobró. */
    cuenta: string | null;
    /** El neto se cobró en efectivo: entró a la caja, no a un banco. */
    cobro_en_efectivo: boolean;
    /** N° de operación del depósito del neto, para ubicarlo en el banco; en efectivo, el recibo de caja. */
    numero_operacion: string | null;
    /** Cuándo depositó el cliente la detracción en el Banco de la Nación. */
    fecha_detraccion: string | null;
    constancia_detraccion: string | null;
    observacion: string | null;
    /**
     * «Facturado a»: la razón social y el RUC impresos en la factura. Se leen
     * del PDF; en las cargadas a mano nacen con el cliente de la GR.
     */
    cliente: string | null;
    cliente_ruc: string | null;
    /** El PDF de la factura, si se subió. */
    archivo_url: string | null;
    /** Cuántos viajes cubre esta factura. */
    viajes_count: number;
    /** Todos los viajes que cubre, aunque caigan en otra página del listado. */
    viaje_ids: number[];
};

/**
 * La fila de la cobranza: exactamente las mismas columnas de operación que
 * `/viajes` —se factura contra el viaje entero, no contra un resumen— más el
 * estado del cobro y su factura.
 */
export type ViajeContable = Omit<ViajeListItem, 'facturas'> & {
    /** `sin_facturar` | `facturado` | `falta_detraccion` | `pagado` | `no_facturable`. */
    estado: string;
    estado_label: string;
    /** Por qué se decidió no cobrar esta GR; null si no se dijo o sí se cobra. */
    motivo_no_facturable: string | null;
    /**
     * Vacío cuando el viaje todavía no se facturó; casi siempre una, pero el
     * flete y la estadía pueden ir en facturas distintas. Ordenadas por emisión.
     */
    facturas: FacturaResumen[];
    /** Cuándo llegó el papel de la GR a la oficina; null si todavía no. */
    gr_fisica_recibida_at: string | null;
};

/**
 * Un viaje marcado para facturar. Lleva el N° de GR además del id porque la
 * selección cruza páginas: los que quedaron en otra página no están en la
 * tabla y la barra los tiene que poder nombrar igual. `facturado` permite
 * avisar que la factura nueva se suma a una que ya tiene.
 */
export type ViajeSeleccionado = Pick<ViajeContable, 'id' | 'numero_gr'> & {
    facturado: boolean;
};

/** Totales por moneda: sumar soles con dólares daría un número sin sentido. */
export type ResumenMoneda = {
    moneda: string;
    simbolo: string;
    /** El neto que falta que entre a las cuentas de la empresa. */
    por_cobrar: number;
    /** La detracción que falta que el cliente deposite en el Banco de la Nación. */
    detraccion_por_cobrar: number;
    /** La detracción que la empresa tiene que depositar por los clientes que le pagan el total. */
    detraccion_por_depositar: number;
    /** Lo que ya entró, neto y detracción. */
    cobrado: number;
};

/** Lo que falta facturar de un mes, ya con su etiqueta lista para mostrar. */
export type MesPorFacturar = {
    /** `YYYY-MM`, el mismo valor que acepta el filtro de mes. */
    mes: string;
    label: string;
    viajes: number;
};

export type ResumenCobranza = {
    montos: ResumenMoneda[];
    /** Viajes sin factura, desglosados por mes y del más reciente al más antiguo. */
    por_facturar: MesPorFacturar[];
    /** Facturas distintas alcanzadas por los filtros. */
    facturas: number;
    /**
     * De esas, las que también cobran GR fuera de los filtros: entran a los
     * totales solo por la parte de las GR que están dentro.
     */
    repartidas: number;
    /** Facturas cobradas que no dicen por dónde entró la plata (banco o efectivo). */
    sin_entidad: number;
    /** Facturas registradas cuyo monto todavía no se cargó. */
    sin_monto: number;
};

export type FiltrosContabilidad = {
    buscar: string | null;
    cliente: string | null;
    estado: string | null;
    tipo_carga: string | null;
    /** Un mes completo, en formato `YYYY-MM`. Excluyente con `desde`/`hasta`. */
    mes: string | null;
    desde: string | null;
    hasta: string | null;
};

export type CuentaOpcion = {
    id: number;
    /** `banco` | `caja` (efectivo). */
    tipo: string;
    alias: string;
    banco: string;
    /** Null en la caja. */
    numero_cuenta: string | null;
    moneda: string;
};

export type CuentaBancaria = {
    id: number;
    /** `banco` | `caja` (efectivo). */
    tipo: string;
    banco: string;
    alias: string;
    /** Null en la caja. */
    numero_cuenta: string | null;
    cci: string | null;
    moneda: string;
    moneda_label: string;
    activa: boolean;
    notas: string | null;
    /** Cuántas facturas se cobraron por acá; con una o más, la cuenta no se borra. */
    facturas_count: number;
};

/** Una GR que se puede asociar a mano a una factura de la bandeja. */
export type GrCandidata = {
    id: number;
    numero_gr: string;
    fecha_traslado: string;
    destino: string | null;
    /** Cae dentro del período que cobra la factura: viene marcada. */
    sugerida: boolean;
};

/**
 * Una factura que no cubre ninguna GR: se subió en PDF y no se pudo asociar
 * sola, o se quedó sin viajes. Espera en la bandeja «Facturas por asociar».
 */
/** Una factura anulada, con lo que hace falta para entender por qué y restaurarla. */
export type FacturaAnulada = {
    id: number;
    numero: string;
    fecha_emision: string;
    cliente: string | null;
    total: number | null;
    simbolo: string;
    archivo_url: string | null;
    motivo: string | null;
    anulada_el: string | null;
    anulada_por: string | null;
    /** Las GR que cobraba al anularse. */
    guias: string[];
    restaurable: boolean;
};

export type FacturaPorAsociar = {
    id: number;
    numero: string;
    fecha_emision: string;
    cliente: string | null;
    cliente_ruc: string | null;
    neto: number | null;
    simbolo: string;
    archivo_url: string | null;
    /** Las GR que cita el PDF (las que no estaban en el sistema). */
    gr_citadas: string[];
    periodo_desde: string | null;
    periodo_hasta: string | null;
    /** Por qué no se asoció sola, listo para mostrar. */
    motivo: string;
    candidatas: GrCandidata[];
};

/** Lo que pasó con cada PDF de una subida de facturas. */
export type ResultadoImportacionFactura = {
    archivo: string;
    reconocida: boolean;
    numero: string | null;
    /** False si la factura ya existía y se actualizó con el PDF. */
    nueva: boolean;
    asociadas: string[];
    alertas: string[];
};

/** Una factura que todavía debe algo: lo que se le puede aplicar a un cobro. */
export type FacturaPorCobrar = {
    id: number;
    numero: string;
    fecha_emision: string;
    cliente_ruc: string | null;
    cliente: string | null;
    neto: number;
    /** Lo que le falta cobrar: el tope de lo que se le puede aplicar. */
    saldo: number;
    moneda: string;
};

export type CuentaDeCobro = { id: number; alias: string; moneda: string };

export type ClienteDeCobro = { id: number; alias: string; ruc: string | null };

/** Un depósito y lo que pagó. */
export type Cobro = {
    id: number;
    fecha: string;
    cuenta: string | null;
    numero_operacion: string | null;
    cliente_id: number | null;
    cliente: string | null;
    monto: number;
    moneda: string;
    simbolo: string;
    /** Lo repartido entre sus facturas. */
    aplicado: number;
    /** Lo que todavía no paga ninguna factura. */
    saldo_a_favor: number;
    facturas: { id: number; numero: string; monto: number }[];
    observacion: string | null;
    registrado_por: string | null;
    anulado: boolean;
    anulado_el: string | null;
    anulado_por: string | null;
    motivo_anulacion: string | null;
    /** Tiene saldo a favor y el usuario puede repartirlo. */
    aplicable: boolean;
    anulable: boolean;
};

/** Un tramo de números seguidos que faltan en el correlativo. */
export type RangoFaltante = {
    desde: number;
    hasta: number;
    cantidad: number;
    /** La fecha de la última factura anterior al hueco: sitúa de cuándo es. */
    despues_del: string | null;
};

export type CorrelativoFaltante = {
    serie: string;
    faltan: number;
    rangos: RangoFaltante[];
};

/** Un mes de la cobranza, con lo que tiene suelto y si está cerrado. */
export type MesDeCobranza = {
    /** `AAAA-MM`. */
    mes: string;
    label: string;
    cerrado: boolean;
    cerrado_por: string | null;
    cerrado_el: string | null;
    en_curso: boolean;
    facturas: number;
    sin_cobrar: number;
    gr_sin_facturar: number;
};
