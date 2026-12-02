<?php

namespace App\Enums;

/**
 * Los roles base de la empresa: las áreas que existen de verdad, con el
 * paquete de permisos con que nace cada una. Viven en código (como los
 * permisos) para que todos los ambientes tengan los mismos y cada permiso
 * nuevo le llegue a quien le toca.
 *
 * Desde el panel se pueden ajustar y crear roles propios; lo de acá es el
 * punto de partida: se aplica al crear un permiso nuevo y al reordenar los
 * roles con una migración.
 *
 * Programación es el administrador del sistema (`admin`). «Taller»,
 * «Almacén» y «Contador» fueron roles hasta el 02-12-2026 y nadie los tenía:
 * su trabajo es de Operaciones y de Facturación. Siguen acá, retirados, para
 * las migraciones que los nombran.
 *
 * Borrar (unidades, conductores, GR, clientes, cotizaciones) es solo del
 * administrador: deja huecos en el historial.
 */
enum RolBase: string
{
    case Admin = 'admin';
    case Gerencia = 'gerencia';
    case AsistenteGerencia = 'asistente_gerencia';
    case Operaciones = 'operaciones';
    case Sso = 'sso';
    case CentroControl = 'centro_control';
    case Abastecimiento = 'abastecimiento';
    case Rrhh = 'rrhh';
    case Ti = 'ti';
    case Mecanico = 'mecanico';
    case Facturacion = 'facturacion';

    /** Retirados: ya no son roles de la empresa. */
    case Taller = 'taller';
    case Contador = 'contador';
    case Almacen = 'almacen';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Programación (administrador)',
            self::Gerencia => 'Gerencia',
            self::AsistenteGerencia => 'Asistente de Gerencia',
            self::Operaciones => 'Operaciones',
            self::Sso => 'Seguridad y Salud Ocupacional',
            self::CentroControl => 'Centro de Control',
            self::Abastecimiento => 'Abastecimiento',
            self::Rrhh => 'Recursos Humanos',
            self::Ti => 'TI',
            self::Mecanico => 'Mecánicos',
            self::Facturacion => 'Facturación',
            self::Taller => 'Taller (retirado)',
            self::Contador => 'Contador (retirado)',
            self::Almacen => 'Almacén (retirado)',
        };
    }

    /**
     * Si dejó de ser un rol de la empresa. Los retirados no se crean en
     * ningún ambiente ni reciben los permisos nuevos.
     */
    public function estaRetirado(): bool
    {
        return in_array($this, [self::Taller, self::Contador, self::Almacen], true);
    }

    /**
     * Los roles que existen hoy en la empresa.
     *
     * @return list<self>
     */
    public static function vigentes(): array
    {
        return array_values(array_filter(self::cases(), fn (self $rol): bool => ! $rol->estaRetirado()));
    }

    /**
     * @return list<Permiso>
     */
    public function permisos(): array
    {
        return match ($this) {
            self::Admin => Permiso::cases(),

            // Ve todo y casi no modifica nada: aprueba las compras (y pide
            // las suyas, que nacen aprobadas), el combustible por encima del
            // tope y el de una unidad no apta.
            // La asistente de gerencia hace lo mismo que gerencia: también
            // aprueba y paga.
            self::Gerencia, self::AsistenteGerencia => [
                ...array_values(array_filter(Permiso::cases(), fn (Permiso $permiso): bool => str_ends_with($permiso->value, '.ver'))),
                Permiso::AbastecimientoExcederTope, Permiso::AbastecimientoDespacharNoApta,
                Permiso::AlmacenVerCostos,
                Permiso::ComprasSolicitar, Permiso::ComprasAprobar, Permiso::ComprasAprobarEmergencia, Permiso::ComprasParciales,
                // Las compras las paga gerencia, no contabilidad: quien
                // aprueba es quien hace la transferencia.
                Permiso::ComprasPagar,
                // Aprueba todos los vales de gasto —también los suyos, que
                // nacen aprobados— y lleva sus categorías.
                Permiso::GastosSolicitar, Permiso::GastosAprobar, Permiso::GastosAnular, Permiso::GastosCategorias,
            ],

            // Programa los tickets, sube y asigna las GR, registra la llegada
            // y avisa. Mantiene el padrón de unidades, sin borrar. Además
            // hace de taller y de almacén: da el OK de salida, lleva las
            // órdenes de trabajo, el mantenimiento, lo que entra y sale del
            // almacén, y pide las compras con sus cotizaciones.
            self::Operaciones => [
                Permiso::TableroVer,
                Permiso::ProgramacionVer, Permiso::ProgramacionCrear, Permiso::ProgramacionEditar,
                Permiso::ProgramacionEliminar, Permiso::ProgramacionAvisar,
                Permiso::ProgramacionAsignarGr, Permiso::ProgramacionLlegada,
                Permiso::ViajesVer, Permiso::ViajesRegistrar, Permiso::ViajesEmitir, Permiso::ViajesEditar, Permiso::ViajesAnular,
                Permiso::TallerVer, Permiso::AbastecimientoVer,
                Permiso::VehiculosVer, Permiso::VehiculosCrear, Permiso::VehiculosEditar,
                Permiso::ConductoresVer,
                Permiso::NovedadesRegistrar, Permiso::NovedadesLevantar,
                // Lleva el ciclo de la orden de trabajo: crea la pre-orden y
                // elige al mecánico, aprueba su requerimiento y valida el
                // trabajo terminado.
                Permiso::MantenimientoVer, Permiso::MantenimientoSolicitar, Permiso::MantenimientoGestionar,
                // Ajusta los planes preventivos: renombra, cambia o quita ítems.
                Permiso::MantenimientoConfigurar,
                Permiso::ClientesVer, Permiso::CotizacionesVer,
                // El jefe de operaciones pide y aprueba lo de una unidad
                // parada en ruta.
                Permiso::ComprasVer, Permiso::ComprasSolicitar, Permiso::ComprasAprobarEmergencia,
                Permiso::GastosSolicitar,
                // Lo que era del taller.
                Permiso::TallerRevisar,
                Permiso::MantenimientoRegistrarKm, Permiso::MantenimientoLlantas, Permiso::MantenimientoEquipamiento,
                // Lo que era del almacén.
                Permiso::AlmacenVer, Permiso::AlmacenVerCostos, Permiso::AlmacenCatalogo,
                Permiso::AlmacenIngresar, Permiso::AlmacenDespachar,
                Permiso::AlmacenInventariar, Permiso::AlmacenAnular,
            ],

            // Seguridad y Salud Ocupacional, Centro de Control y TI miran:
            // las GR y los viajes, y los datos de los conductores. Como el
            // resto del personal administrativo, piden vales de gasto.
            self::Sso, self::CentroControl, self::Ti => [
                Permiso::ViajesVer, Permiso::ConductoresVer,
                Permiso::GastosSolicitar,
            ],

            // El OK de salida de cada ticket, el mantenimiento de la flota y
            // el almacén del taller: quien da el apto también supervisa lo
            // que entra y sale. No ve costos ni anula: eso sigue aparte.
            self::Taller => [
                Permiso::TableroVer, Permiso::ProgramacionVer,
                Permiso::TallerVer, Permiso::TallerRevisar,
                Permiso::VehiculosVer,
                Permiso::MantenimientoVer, Permiso::MantenimientoRegistrarKm, Permiso::MantenimientoGestionar,
                Permiso::MantenimientoSolicitar,
                Permiso::MantenimientoLlantas, Permiso::MantenimientoEquipamiento,
                Permiso::NovedadesRegistrar, Permiso::NovedadesLevantar,
                Permiso::AlmacenVer, Permiso::AlmacenCatalogo,
                Permiso::AlmacenIngresar, Permiso::AlmacenDespachar, Permiso::AlmacenInventariar,
                Permiso::ComprasVer, Permiso::ComprasSolicitar,
                Permiso::GastosSolicitar,
            ],

            // Autoriza el combustible, registra los vouchers, deposita los
            // viáticos y liquida los tickets. Lo ya registrado lo corrige el
            // admin; abastecimiento solo corrige el precio del voucher.
            self::Abastecimiento => [
                Permiso::TableroVer, Permiso::ProgramacionVer, Permiso::ProgramacionCerrar,
                Permiso::TallerVer, Permiso::VehiculosVer,
                Permiso::AbastecimientoVer, Permiso::AbastecimientoRegistrar,
                Permiso::AbastecimientoConfigurar, Permiso::AbastecimientoViaticos,
                Permiso::GastosSolicitar,
            ],

            // Factura los fletes, les hace el seguimiento y registra lo que
            // pagaron los clientes. Las compras no son suyas: son de gerencia.
            self::Facturacion, self::Contador => [
                Permiso::TableroVer, Permiso::ProgramacionVer, Permiso::ProgramacionCerrar,
                Permiso::ViajesVer, Permiso::VehiculosVer,
                Permiso::AbastecimientoVer, Permiso::AbastecimientoViaticos,
                Permiso::CobranzaVer, Permiso::CobranzaGestionar, Permiso::CobranzaAnular, Permiso::CobranzaCerrarMes,
                Permiso::CuentasVer, Permiso::CuentasGestionar,
                // Pide sus vales de gasto como cualquier área; los de las
                // demás no los ve: facturación cobra, gerencia gasta.
                Permiso::GastosSolicitar,
            ],

            // El padrón de conductores y la asistencia, sin borrar.
            self::Rrhh => [
                Permiso::TableroVer,
                Permiso::ConductoresVer, Permiso::ConductoresCrear, Permiso::ConductoresEditar,
                Permiso::AsistenciaVer, Permiso::AsistenciaMarcar, Permiso::AsistenciaAjustar,
                Permiso::GastosSolicitar,
            ],

            // El almacén del taller: el catálogo, lo que entra y lo que sale,
            // los conteos y el kardex valorizado.
            self::Almacen => [
                Permiso::TableroVer, Permiso::VehiculosVer, Permiso::MantenimientoVer,
                Permiso::AlmacenVer, Permiso::AlmacenVerCostos, Permiso::AlmacenCatalogo,
                Permiso::AlmacenIngresar, Permiso::AlmacenDespachar,
                Permiso::AlmacenInventariar, Permiso::AlmacenAnular,
                Permiso::ComprasVer, Permiso::ComprasSolicitar,
                Permiso::GastosSolicitar,
            ],

            // Solo ve las órdenes de trabajo que taller le asignó: las
            // empieza, marca sus tareas, sube las fotos y las termina. No ve
            // el tablero, la flota, el almacén ni los costos.
            self::Mecanico => [
                Permiso::MantenimientoEjecutar,
            ],
        };
    }

    public function tiene(Permiso $permiso): bool
    {
        return in_array($permiso, $this->permisos(), true);
    }

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
