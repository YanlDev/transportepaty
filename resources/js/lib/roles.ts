/**
 * El nombre con que se muestra cada rol base. Los roles creados a mano desde
 * el panel se muestran como se escribieron.
 */
const NOMBRES_ROL: Record<string, string> = {
    admin: 'Programación (administrador)',
    gerencia: 'Gerencia',
    asistente_gerencia: 'Asistente de Gerencia',
    operaciones: 'Operaciones',
    sso: 'Seguridad y Salud Ocupacional',
    centro_control: 'Centro de Control',
    abastecimiento: 'Abastecimiento',
    rrhh: 'Recursos Humanos',
    ti: 'TI',
    mecanico: 'Mecánicos',
    facturacion: 'Facturación',
    // Retirados el 02-12-2026: solo aparecen si alguien todavía los tiene.
    taller: 'Taller (retirado)',
    contador: 'Contador (retirado)',
    almacen: 'Almacén (retirado)',
};

export function nombreRol(rol: string): string {
    return NOMBRES_ROL[rol] ?? rol;
}

/** Qué hace cada rol base, en una frase. */
const DESCRIPCIONES_ROL: Record<string, string> = {
    admin: 'Tiene todo y reparte los permisos. Es el único que maneja usuarios y roles.',
    gerencia:
        'Ve todo el sistema. Pide, aprueba y paga las compras; aprueba los vales de gasto y las excepciones (combustible por encima del tope).',
    asistente_gerencia:
        'Lo mismo que Gerencia: ve todo, pide, aprueba y paga compras, y aprueba vales de gasto.',
    operaciones:
        'Programa los tickets, sube y asigna las GR y registra la llegada. Da el OK de salida, lleva las órdenes de trabajo y el mantenimiento, y hace de almacén: pide las compras con sus cotizaciones, recibe y entrega.',
    sso: 'Ve las GR, los viajes y los datos de los conductores. Pide vales de gasto.',
    centro_control:
        'Ve las GR, los viajes y los datos de los conductores. Pide vales de gasto.',
    ti: 'Ve las GR, los viajes y los datos de los conductores. Pide vales de gasto.',
    facturacion:
        'Factura los fletes, les hace el seguimiento y registra lo que pagaron los clientes. No lleva compras.',
    abastecimiento:
        'Autoriza el combustible, registra los vouchers, deposita viáticos y liquida los tickets.',
    rrhh: 'Maneja el padrón de conductores y la asistencia.',
    mecanico:
        'Solo ve las órdenes que le asignaron: arma el requerimiento (tareas, repuestos y fotos), y con la orden aprobada la ejecuta y la termina.',
};

export function descripcionRol(rol: string): string | null {
    return DESCRIPCIONES_ROL[rol] ?? null;
}
