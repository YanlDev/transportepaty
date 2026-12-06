/** `falta` | `completo` | `contado` | `sin_contar`. */
export type EstadoEquipamiento =
    | 'falta'
    | 'completo'
    | 'contado'
    | 'sin_contar';

/** Una pieza con código propio: este extintor, este botiquín. */
export type PiezaEquipamiento = {
    id: number;
    codigo: string;
    /** Qué es: capacidad, tipo, marca. */
    descripcion: string | null;
    serie: string | null;
    vence_el: string | null;
    vencido: boolean;
    por_vencer: boolean;
    /** El fierro en el que está: de ahí sale si se traslada o se da de baja. */
    vehiculo_id: number;
    /** Va en la carreta que la unidad jala, no en el tracto. */
    en_carreta: boolean;
};

/** Lo que un fierro de la unidad tiene de un ítem. */
export type ParteDeItem = {
    vehiculo_id: number;
    asignado: number;
    con_historial: boolean;
};

/** Un ítem del catálogo frente a lo que la unidad tiene asignado. */
export type ItemCarreta = {
    id: number;
    nombre: string;
    /** Su artículo en el almacén; null si todavía no se le creó. */
    articulo_id: number | null;
    lleva_vencimiento: boolean;
    /** Cada una lleva su código propio. */
    por_pieza: boolean;
    /** Al vencer se manda a recargar (el extintor): se cambia por otro. */
    se_recarga: boolean;
    /** Las que la unidad tiene, ya con código. */
    piezas: PiezaEquipamiento[];
    /** Las que tiene y todavía no llevan código. */
    sin_codigo: number;
    /** Null: se cuenta, pero no avisa faltantes. */
    minimo: number | null;
    /** Lo que tiene: saldo inicial + vales de almacén ± traslados − bajas. */
    asignado: number;
    /** De lo asignado, cuánto está en el tracto y cuánto en la carreta. */
    en_tracto: number;
    en_carreta: number;
    /** Dónde suele ir: lo que se propone al levantarlo por primera vez. */
    va_en: 'tracto' | 'carreta';
    partes: { tracto: ParteDeItem | null; carreta: ParteDeItem | null };
    /** Null si la unidad no tiene nada cargado ni contado. */
    buenas: number | null;
    danadas: number | null;
    /** Lo que el último conteo no encontró y nadie explicó. */
    sin_explicar: number;
    faltan: number;
    /** Ya tiene movimientos: el conteo solo comprueba, no agrega. */
    con_historial: boolean;
    vence_el: string | null;
    vencido: boolean;
    por_vencer: boolean;
};

export type EquipamientoCarreta = {
    id: number;
    placa: string;
    marca: string | null;
    tipo: 'tracto' | 'carreta';
    conteo_fecha: string | null;
    items: ItemCarreta[];
    faltan: number;
    /** Ítems con la fecha de vencimiento pasada. */
    vencidos: number;
    estado: EstadoEquipamiento;
    estado_label: string;
};

/**
 * La unidad como conjunto: el tracto con la carreta y el conductor con los
 * que anda hoy. Sus ítems y sus faltantes son los de los dos fierros juntos.
 */
export type UnidadEquipada = EquipamientoCarreta & {
    carreta: { id: number; placa: string } | null;
    conductor: string | null;
    /** Null: el tracto todavía no se acopló con nadie. */
    acoplada_desde: string | null;
    pendiente: PendienteDeUnidad;
};

/**
 * Lo que cambió en la unidad desde su último levantamiento sin que nadie la
 * repasara: el conductor (falta entregarle), la carreta (falta revisar la
 * nueva) o los dos. Null si está al día.
 */
export type PendienteDeUnidad = 'conductor' | 'carreta' | 'ambos' | null;

/** Con qué carreta y qué conductor anduvo un tracto, y en qué fechas. */
export type AcopleDeUnidad = {
    id: number;
    tracto: { id: number; placa: string };
    carreta: { id: number; placa: string } | null;
    conductor: { id: number; nombre: string } | null;
    desde: string;
    /** Null: es el que rige hoy. */
    hasta: string | null;
    nota: string | null;
    usuario: string | null;
};

/** Lo que se puede elegir al acoplar; `con` es el tracto con el que está hoy. */
export type OpcionesDeAcople = {
    carretas: { id: number; placa: string; con: string | null }[];
    conductores: { id: number; nombre: string; con: string | null }[];
    /** Lo que dice el último ticket, cuando el tracto nunca se acopló. */
    propuesta: {
        carreta_id: number | null;
        conductor_id: number | null;
    } | null;
};

export type ItemCatalogo = {
    id: number;
    nombre: string;
    minimo: number | null;
    aplica_a: 'carreta' | 'tracto' | 'todas';
    lleva_vencimiento: boolean;
    por_pieza: boolean;
    /** El código de su artículo en el almacén. */
    articulo: string | null;
};

/** Una foto tomada en un levantamiento. */
export type FotoEquipamiento = { id: number; url: string };

export type ConteoEquipamiento = {
    id: number;
    fecha: string;
    observacion: string | null;
    usuario: string | null;
    /** Quien recibió la unidad en ese levantamiento. */
    conductor: string | null;
    /** Quien la tenía hasta ese día, si no es el mismo que la recibió. */
    entrego: string | null;
    /** La carreta que la unidad jalaba ese día. */
    carreta: string | null;
    /** Lo que la unidad debía tener y no apareció en ese levantamiento. */
    faltaron: { item: string; cantidad: number }[];
    /** La foto o el PDF del acta ya firmada. */
    acta_firmada: string | null;
    detalles: {
        item: string;
        buenas: number;
        danadas: number;
        /** Estaba en la carreta, no en el tracto. */
        en_carreta: boolean;
        nota: string | null;
        fotos: FotoEquipamiento[];
        /** Estaba igual: las fotos son de ese levantamiento anterior. */
        fotos_del: string | null;
    }[];
};

/** Un saldo inicial, un traslado o una baja de equipamiento de la unidad. */
export type MovimientoEquipamiento = {
    id: number;
    tipo: 'saldo_inicial' | 'traslado' | 'baja' | 'reingreso';
    tipo_label: string;
    item: string;
    /** El código de la pieza que se movió, si el ítem va por pieza. */
    codigo: string | null;
    cantidad: number;
    fecha: string;
    /** Suma a lo que tiene la unidad (saldo inicial o traslado que llega). */
    entra: boolean;
    /** En un traslado, la otra unidad. */
    otra_placa: string | null;
    motivo: string | null;
    usuario: string | null;
    anulado: boolean;
    motivo_anulacion: string | null;
};

/** Lo que no apareció en una entrega, a cargo de quien tenía la unidad. */
export type FaltanteDeEntrega = {
    fecha: string;
    unidad: string;
    item: string;
    cantidad: number;
    a_cargo_de: string | null;
    recibio: string | null;
};

/** El equipamiento visto desde la ficha del conductor. */
export type EquipamientoDeConductor = {
    /** La unidad que tiene a cargo hoy; null si no está acoplado a ninguna. */
    unidad: {
        tracto_id: number;
        tracto: string;
        carreta: string | null;
        desde: string;
    } | null;
    /** El último levantamiento en el que recibió una unidad. */
    ultima_entrega: { conteo_id: number; fecha: string; unidad: string } | null;
    faltantes: FaltanteDeEntrega[];
};

/** Una pieza con código que una unidad devolvió y sigue en el almacén. */
export type PiezaEnAlmacen = {
    id: number;
    codigo: string;
    item_id: number;
    item: string;
    descripcion: string | null;
    vence_el: string | null;
    /** La placa de la unidad que la devolvió. */
    vino_de: string | null;
};

/** Un envío de extintores a recargar. */
export type RecargaDeEquipamiento = {
    id: number;
    numero: string;
    proveedor: string;
    enviado_el: string;
    /** Null mientras siguen donde el proveedor. */
    recibido_el: string | null;
    costo: number | null;
    observacion: string | null;
    usuario: string | null;
    /** El vale de gasto con que se pidió pagar la recarga. */
    vale: {
        id: number;
        numero: string;
        situacion: string;
        monto: number;
    } | null;
    piezas: {
        id: number;
        codigo: string;
        item: string;
        vencia_el: string | null;
        vence_el: string | null;
    }[];
};
