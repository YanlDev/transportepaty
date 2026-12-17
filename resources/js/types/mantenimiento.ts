import type { ServicioTercero } from '@/types/compras';

/** `vencido` | `proximo` | `al_dia` | `sin_datos`. */
export type EstadoMantenimiento =
    | 'vencido'
    | 'proximo'
    | 'al_dia'
    | 'sin_datos';

/** Un servicio del plan frente a la unidad: cuándo se hizo y cuándo toca. */
export type ServicioUnidad = {
    id: number;
    codigo: string;
    nombre: string;
    nivel: number;
    intervalo_km: number;
    intervalo_meses: number | null;
    /** Km de la última preventiva de este nivel o mayor; null si nunca. */
    ultimo_km: number | null;
    ultima_fecha: string | null;
    proximo_km: number | null;
    /** Negativo si ya se pasó. Null sin km o sin historial. */
    faltan_km: number | null;
    /** Cuando el servicio vence también por meses. */
    vence_el: string | null;
    estado: EstadoMantenimiento;
    estado_label: string;
};

/** Una fila del semáforo de la flota. */
export type UnidadMantenimiento = {
    id: number;
    placa: string;
    marca: string | null;
    /** El plan de su marca. */
    plan_id: number | null;
    modelo: string | null;
    anio: number | null;
    km_actual: number | null;
    /** Cuándo se anotó el último km. */
    km_fecha: string | null;
    /** El último km es viejo: el semáforo sale de un dato desactualizado. */
    km_desactualizado: boolean;
    estado: EstadoMantenimiento;
    estado_label: string;
    proximo: ServicioUnidad | null;
    /** Ítems del próximo servicio que no alcanzan en el almacén. Solo en el semáforo. */
    faltan_repuestos?: number;
};

export type ResumenMantenimiento = {
    estado: EstadoMantenimiento;
    label: string;
    cantidad: number;
}[];

/** Un tracto para el selector de «Registrar km». */
export type TractoKm = {
    id: number;
    placa: string;
    marca: string | null;
    km_actual: number | null;
};

export type RepuestoAPreparar = {
    /** El código del paquete al que pertenece (X, S…). */
    servicio: string;
    descripcion: string;
    cantidad: number | null;
    unidad: string | null;
    /** Una calibración, la mano de obra: no sale del almacén. */
    es_servicio: boolean;
    /** El artículo del almacén que lo cubre; null si falta ligarlo en el plan. */
    articulo_id: number | null;
    articulo: string | null;
    stock: number | null;
    /** Lo que ya salió del almacén para la orden. */
    despachado: number;
    /** Todavía no salió para la orden lo que pide el plan. */
    falta: boolean;
    /** El almacén no tiene lo que pide el plan. */
    falta_stock: boolean;
};

/** Una línea de entrega: lo que el almacén le puso a una orden o unidad. */
export type LineaMaterial = {
    id: number;
    salida_id: number;
    vale: string;
    fecha: string;
    orden_trabajo_id: number | null;
    articulo_id: number;
    codigo: string;
    nombre: string;
    unidad: string;
    cantidad: number;
    devuelto: number;
    /** Neto de devoluciones. Null para quien no ve costos. */
    costo: number | null;
};

/** Lo que una orden consumió del almacén y lo que su nivel le pide. */
export type MaterialesOrden = {
    lineas: LineaMaterial[];
    costo: number | null;
    requeridos: RepuestoAPreparar[];
    /** Servicios de terceros pedidos para la orden, con su pedido de compra. */
    terceros: ServicioTercero[];
    puede_pedir_compra: boolean;
    puede_despachar: boolean;
    ve_almacen: boolean;
    /** Pedidos con servicios hechos sin orden, para ligarlos a esta. */
    pedidos_ligables: PedidoLigable[];
    /** Lo pagado sin pedido de servicio: la contingencia. */
    gastos: GastoManual[];
};

export type PedidoLigable = {
    id: number;
    numero: string;
    proveedor: string;
    servicios: string;
    total: number;
    estado: string;
};

/** Un gasto que se anotó a mano en la orden, con su comprobante. */
export type GastoManual = {
    id: number;
    descripcion: string;
    proveedor: string | null;
    numero_comprobante: string | null;
    monto: number;
    fecha: string | null;
    comprobantes: { id: number; url: string; es_pdf: boolean }[];
};

export type OrdenResumen = {
    id: number;
    fecha: string;
    tipo: string;
    tipo_label: string;
    /** El código del servicio del plan, en las preventivas. */
    servicio: string | null;
    estado: string;
    estado_label: string;
    kilometraje: number | null;
    trabajo: string;
    tecnico: string | null;
    fotos: number;
    numero: string;
    /** Lo que salió del almacén para la orden. Null para quien no ve costos. */
    costo: number | null;
    anulada: boolean;
    motivo_anulacion: string | null;
    justificacion_materiales: string | null;
};

export type LecturaResumen = {
    id: number;
    kilometraje: number;
    leido_en: string;
    usuario: string | null;
    observacion: string | null;
    foto_url: string | null;
};

/** Un servicio del plan, para elegirlo en una orden preventiva. */
export type ServicioPlan = {
    id: number;
    codigo: string;
    nombre: string;
    intervalo_km: number;
};

export type FotoOrden = {
    id: number;
    coleccion: 'antes' | 'despues';
    url: string;
};

/** Los km (y meses) de un nivel X · S · M · L de una marca. */
export type NivelPlan = {
    codigo: string;
    intervalo_km: number;
    intervalo_meses: number | null;
};

/** Una marca con plan, para las tarjetas del tablero. */
export type MarcaMantenimiento = {
    id: number;
    marca: string;
    nombre: string;
    logo_url: string | null;
    niveles: NivelPlan[];
};

export type RepuestoPlan = {
    descripcion: string;
    codigo: string | null;
    cantidad: number | null;
    unidad: string | null;
    articulo_id: number | null;
    es_servicio: boolean;
};

/** Un artículo del almacén, para ligarlo a un ítem del plan. */
export type ArticuloDelPlan = {
    id: number;
    codigo: string;
    nombre: string;
    numero_parte: string | null;
    unidad: string;
};

/** Un nivel del plan tal como se edita. */
export type ServicioEditable = NivelPlan & {
    nombre: string;
    /** Las órdenes ya registradas con este nivel: si hay, no se puede quitar. */
    ordenes: number;
    repuestos: RepuestoPlan[];
};

export type PlanEditable = {
    id: number;
    marca: string;
    nombre: string;
    logo_url: string | null;
    /** Los tractos de la marca que siguen este plan. */
    unidades: number;
    servicios: ServicioEditable[];
};

/** Una tarea de la orden: el mecánico la marca cuando la hizo. */
export type TareaDeOrden = {
    id: number;
    descripcion: string;
    hecha: boolean;
    hecha_por: string | null;
    /** Quien la marcó por el mecánico; null si la marcó él. */
    registrada_por: string | null;
    hecha_at: string | null;
};

/** Un paso dado en la orden, con el usuario que lo dio. */
export type PasoDeOrden = {
    paso: string;
    usuario: string | null;
    /** Quien anotó el paso por el mecánico; null si lo anotó él mismo. */
    registrado_por: string | null;
    cuando: string | null;
    nota: string | null;
};

/** Un movimiento de llantas de la unidad mientras la orden estuvo abierta. */
export type LlantaDeOrden = {
    id: number;
    tipo: string;
    posicion: string;
    posicion_destino: string | null;
    fecha: string;
    llanta: string | null;
    usuario: string | null;
};

/** Un repuesto que el mecánico pidió para la orden. */
export type RepuestoPedido = {
    id: number;
    descripcion: string;
    cantidad: number;
    unidad: string | null;
    del_catalogo: boolean;
    /** Lo que hay en el almacén; null si no es del catálogo. */
    stock: number | null;
    /** Pedido con la orden ya aprobada: se aprueba aparte. */
    adicional: boolean;
    aprobado: boolean;
    /** Lo que ya salió con vale; null si no se puede cruzar. */
    entregado: number | null;
    pedido_por: string | null;
    /** Quien lo anotó por el mecánico; null si lo pidió él. */
    registrado_por: string | null;
};

/** Lo que se ve de la ejecución de una orden, para el mecánico y para taller. */
export type EjecucionDeOrden = {
    mecanicos: { id: number; nombre: string; responsable: boolean }[];
    tareas: TareaDeOrden[];
    fotos: FotoOrden[];
    /** Lo que el mecánico pidió, frente a lo que el almacén entregó. */
    repuestos: RepuestoPedido[];
    /** Lo que operaciones pidió cambiar del requerimiento. */
    devolucion_requerimiento: string | null;
    pasos: PasoDeOrden[];
    llantas: LlantaDeOrden[];
    nota_mecanico: string | null;
    /** La causa que encontró el mecánico. */
    diagnostico: string | null;
    observacion_revision: string | null;
};

/** Una orden en la lista del mecánico. */
export type OrdenDeMecanico = {
    id: number;
    numero: string;
    placa: string;
    marca: string | null;
    tipo_unidad: string;
    tipo: string;
    servicio: string | null;
    estado: string;
    estado_label: string;
    urgente: boolean;
    /** Dónde está la unidad si no está en la base. */
    ubicacion: string | null;
    fecha: string;
    trabajo: string;
    tareas_total: number;
    tareas_hechas: number;
    companeros: string[];
    observacion_revision: string | null;
    devolucion_requerimiento: string | null;
};
