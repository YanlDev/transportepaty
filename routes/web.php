<?php

use App\Http\Controllers\AbastecimientoController;
use App\Http\Controllers\AcopleController;
use App\Http\Controllers\ActaEquipamientoController;
use App\Http\Controllers\AdicionalTramoController;
use App\Http\Controllers\AlertaController;
use App\Http\Controllers\Almacen\AlmacenController;
use App\Http\Controllers\Almacen\ArticuloController;
use App\Http\Controllers\Almacen\ConfiguracionAlmacenController;
use App\Http\Controllers\Almacen\IngresoAlmacenController;
use App\Http\Controllers\Almacen\InventarioAlmacenController;
use App\Http\Controllers\Almacen\PagoCompraController;
use App\Http\Controllers\Almacen\ProveedorController;
use App\Http\Controllers\Almacen\RecargaEquipamientoController;
use App\Http\Controllers\Almacen\SalidaAlmacenController;
use App\Http\Controllers\Almacen\ValeCompraController;
use App\Http\Controllers\AprobacionesController;
use App\Http\Controllers\AreaAvisoController;
use App\Http\Controllers\AsistenciaController;
use App\Http\Controllers\BuscadorGlobalController;
use App\Http\Controllers\CategoriaGastoController;
use App\Http\Controllers\CierreDeMesController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CobroController;
use App\Http\Controllers\ComprasYGastosController;
use App\Http\Controllers\ConciliacionCombustibleController;
use App\Http\Controllers\ConductorController;
use App\Http\Controllers\ConductorDocumentoController;
use App\Http\Controllers\ConfiguracionAbastecimientoController;
use App\Http\Controllers\ConfiguracionAlertaController;
use App\Http\Controllers\ConfiguracionController;
use App\Http\Controllers\ConfiguracionProgramacionController;
use App\Http\Controllers\ContabilidadController;
use App\Http\Controllers\CorrelativoController;
use App\Http\Controllers\CotizacionController;
use App\Http\Controllers\CuentaBancariaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DetraccionController;
use App\Http\Controllers\EmisionGreController;
use App\Http\Controllers\EquipamientoCarretaController;
use App\Http\Controllers\FacturaController;
use App\Http\Controllers\GalonesPorTramoController;
use App\Http\Controllers\GastoOrdenController;
use App\Http\Controllers\GuiaPorAsignarController;
use App\Http\Controllers\HistorialController;
use App\Http\Controllers\LecturaKilometrajeController;
use App\Http\Controllers\LlantaAlmacenController;
use App\Http\Controllers\LlantaController;
use App\Http\Controllers\MantenimientoController;
use App\Http\Controllers\MisOrdenesController;
use App\Http\Controllers\NovedadController;
use App\Http\Controllers\OrdenTrabajoController;
use App\Http\Controllers\ParametroCostoController;
use App\Http\Controllers\PiezaEquipamientoController;
use App\Http\Controllers\PlanMantenimientoController;
use App\Http\Controllers\ReciboWhatsappController;
use App\Http\Controllers\ReporteCobranzaController;
use App\Http\Controllers\ReposicionEquipamientoController;
use App\Http\Controllers\RetornoVacioController;
use App\Http\Controllers\RolController;
use App\Http\Controllers\RutaController;
use App\Http\Controllers\SolicitudTrabajoController;
use App\Http\Controllers\TallerController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ValeGastoController;
use App\Http\Controllers\VehiculoController;
use App\Http\Controllers\VehiculoDocumentoController;
use App\Http\Controllers\VerificarValeController;
use App\Http\Controllers\ViajeController;
use App\Http\Controllers\ViaticoController;
use App\Http\Controllers\VueltaController;
use App\Http\Controllers\WhatsappController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// La raíz no muestra landing: siempre redirige al login (los usuarios ya
// autenticados son reenviados al dashboard por el middleware `guest` del login).
Route::redirect('/', '/login')->name('home');

// Los ✓✓ de WhatsApp: los manda el servicio Node del mismo servidor, con su
// token (ver ReciboWhatsappController), no una persona con sesión.
Route::post('whatsapp/recibos', ReciboWhatsappController::class)
    ->withoutMiddleware(PreventRequestForgery::class)
    ->name('whatsapp.recibos');

// Verificación pública de un vale de compra: el proveedor llega por el QR o
// escribe el código impreso. Sin sesión, y con tope de intentos para que no
// se puedan probar códigos al azar.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('verificar-vale', [VerificarValeController::class, 'formulario'])->name('vales.verificar.formulario');
    Route::post('verificar-vale', [VerificarValeController::class, 'buscar'])->name('vales.verificar.buscar');
    Route::get('verificar-vale/{codigo}', [VerificarValeController::class, 'show'])->name('vales.verificar');
});

Route::middleware('auth')->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // El buscador de toda la app: cada quien encuentra solo lo que puede ver.
    Route::get('buscar', BuscadorGlobalController::class)->name('buscar');

    // La puerta única de la configuración: cada ajuste sigue en su
    // pantalla, acá se juntan.
    Route::get('configuracion', [ConfiguracionController::class, 'index'])->name('configuracion.index');

    // Antes del resource: si no, `conductores/{conductor}` se queda con la ruta.
    Route::get('conductores/reporte-documental', [ConductorController::class, 'reporteDocumental'])
        ->name('conductores.reporte-documental');

    Route::resource('conductores', ConductorController::class)
        ->parameters(['conductores' => 'conductor']);

    // El año completo de asistencia va aparte de la ficha: son doce
    // calendarios y ahí adentro dejaban las celdas ilegibles.
    Route::get('conductores/{conductor}/asistencia', [ConductorController::class, 'asistencia'])
        ->name('conductores.asistencia');

    Route::scopeBindings()->group(function () {
        Route::post('conductores/{conductor}/documentos', [ConductorDocumentoController::class, 'store'])
            ->name('conductores.documentos.store');
        Route::patch('conductores/{conductor}/documentos/{documento}/vencimiento', [ConductorDocumentoController::class, 'actualizarVencimiento'])
            ->name('conductores.documentos.vencimiento');
        Route::delete('conductores/{conductor}/documentos/{documento}', [ConductorDocumentoController::class, 'destroy'])
            ->name('conductores.documentos.destroy');
    });

    // Antes del resource para que `clientes/express` no se lea como el `show`
    // de un cliente.
    Route::post('clientes/express', [ClienteController::class, 'storeExpress'])
        ->name('clientes.express');
    Route::resource('clientes', ClienteController::class)
        ->parameters(['clientes' => 'cliente']);

    // El cotizador y el PDF van antes del resource para que
    // `cotizaciones/cotizador` no se lea como el `show` de una cotización.
    Route::get('cotizaciones/cotizador', [CotizacionController::class, 'cotizador'])
        ->name('cotizaciones.cotizador');
    Route::get('cotizaciones/{cotizacion}/pdf', [CotizacionController::class, 'pdf'])
        ->name('cotizaciones.pdf');
    Route::resource('cotizaciones', CotizacionController::class)
        ->parameters(['cotizaciones' => 'cotizacion']);

    Route::get('parametros-costo', [ParametroCostoController::class, 'edit'])
        ->name('parametros-costo.edit');
    Route::put('parametros-costo', [ParametroCostoController::class, 'update'])
        ->name('parametros-costo.update');
    Route::post('parametros-costo/componentes', [ParametroCostoController::class, 'storeComponente'])
        ->name('parametros-costo.componentes.store');
    Route::put('parametros-costo/componentes/{componente}', [ParametroCostoController::class, 'updateComponente'])
        ->name('parametros-costo.componentes.update');

    Route::post('novedades', [NovedadController::class, 'store'])->name('novedades.store');
    Route::post('novedades/{novedad}/levantar', [NovedadController::class, 'levantar'])
        ->name('novedades.levantar');

    Route::get('viajes', [ViajeController::class, 'index'])->name('viajes.index');
    Route::get('viajes/exportar', [ViajeController::class, 'exportar'])->name('viajes.exportar');
    Route::post('viajes', [ViajeController::class, 'store'])->name('viajes.store');
    Route::get('viajes/manual', [ViajeController::class, 'create'])->name('viajes.manual.create');
    Route::post('viajes/manual', [ViajeController::class, 'storeManual'])->name('viajes.manual.store');
    Route::post('viajes/resolver', [ViajeController::class, 'resolver'])->name('viajes.resolver');

    // Armar una GR-transportista con los datos que SUNAT confirma en vivo.
    Route::get('viajes/emitir', [EmisionGreController::class, 'create'])->name('viajes.emitir');
    Route::post('viajes/emitir', [EmisionGreController::class, 'emitir'])->name('viajes.emitir.store');
    Route::post('viajes/emitir/registrar', [EmisionGreController::class, 'registrar'])
        ->name('viajes.emitir.registrar');
    Route::get('viajes/emitir/guia', [EmisionGreController::class, 'guia'])->name('viajes.emitir.guia');
    Route::get('viajes/emitir/vehiculos/{vehiculo}', [EmisionGreController::class, 'vehiculo'])
        ->name('viajes.emitir.vehiculo');
    Route::get('viajes/emitir/conductores/{conductor}', [EmisionGreController::class, 'conductor'])
        ->name('viajes.emitir.conductor');
    Route::patch('viajes/{viaje}/tipo-carga', [ViajeController::class, 'actualizarTipoCarga'])
        ->name('viajes.actualizarTipoCarga');
    Route::patch('viajes/{viaje}/peso', [ViajeController::class, 'actualizarPeso'])
        ->name('viajes.actualizarPeso');
    Route::post('viajes/{viaje}/anulacion', [ViajeController::class, 'anular'])->name('viajes.anular');
    Route::delete('viajes/{viaje}/anulacion', [ViajeController::class, 'reactivar'])->name('viajes.reactivar');
    Route::delete('viajes/{viaje}', [ViajeController::class, 'destroy'])->name('viajes.destroy');

    // La cobranza: la misma tabla de viajes leída desde el dinero. Las
    // cuentas van antes del resto para que `cuentas-bancarias` no se confunda
    // con un parámetro de contabilidad.
    Route::get('contabilidad', [ContabilidadController::class, 'index'])->name('contabilidad.index');
    // Antes de `cuentas` por lo mismo: `exportar` no es un parámetro.
    Route::get('contabilidad/exportar', [ContabilidadController::class, 'exportar'])
        ->name('contabilidad.exportar');
    // Cerrar y reabrir un mes; explicar los números de factura que faltan.
    Route::post('contabilidad/cierres', [CierreDeMesController::class, 'store'])->name('cierres.store');
    Route::delete('contabilidad/cierres/{mes}', [CierreDeMesController::class, 'destroy'])->where('mes', '\\d{4}-\\d{2}')->name('cierres.destroy');
    Route::post('contabilidad/correlativo', [CorrelativoController::class, 'store'])->name('correlativo.store');
    // Los cobros: cada depósito y las facturas que paga.
    Route::get('contabilidad/cobros', [CobroController::class, 'index'])->name('cobros.index');
    Route::post('contabilidad/cobros', [CobroController::class, 'store'])->name('cobros.store');
    Route::post('contabilidad/cobros/{cobro}/aplicaciones', [CobroController::class, 'aplicar'])->name('cobros.aplicar');
    Route::post('contabilidad/cobros/{cobro}/anular', [CobroController::class, 'anular'])->name('cobros.anular');
    // El resumen para la gerencia.
    Route::get('contabilidad/reporte', [ReporteCobranzaController::class, 'index'])->name('contabilidad.reporte');
    // Las detracciones que deposita la empresa por los clientes que le pagan el total.
    Route::get('contabilidad/detracciones', [DetraccionController::class, 'index'])->name('detracciones.index');
    Route::get('contabilidad/cuentas', [CuentaBancariaController::class, 'index'])
        ->name('cuentas-bancarias.index');
    Route::post('contabilidad/cuentas', [CuentaBancariaController::class, 'store'])
        ->name('cuentas-bancarias.store');
    Route::put('contabilidad/cuentas/{cuenta}', [CuentaBancariaController::class, 'update'])
        ->name('cuentas-bancarias.update');
    Route::delete('contabilidad/cuentas/{cuenta}', [CuentaBancariaController::class, 'destroy'])
        ->name('cuentas-bancarias.destroy');

    Route::post('facturas', [FacturaController::class, 'store'])->name('facturas.store');
    // Facturas en PDF: se leen, se registran y se asocian con las GR que citan.
    Route::post('facturas/importar', [FacturaController::class, 'importar'])->name('facturas.importar');
    // Asociar a mano, desde la bandeja «Facturas por asociar».
    Route::post('facturas/{factura}/viajes', [FacturaController::class, 'asociar'])->name('facturas.asociar');
    // PATCH y no PUT: la cobranza se edita celda por celda y cada guardado
    // manda solo el campo que se acaba de tocar.
    Route::patch('facturas/{factura}', [FacturaController::class, 'update'])->name('facturas.update');
    // Una factura no se borra: se anula con su motivo, y se puede restaurar.
    Route::post('facturas/{factura}/anular', [FacturaController::class, 'anular'])->name('facturas.anular');
    Route::post('facturas/{factura}/restaurar', [FacturaController::class, 'restaurar'])->name('facturas.restaurar');
    // Si el papel de la GR ya llegó a la oficina: lo marca la cobranza.
    Route::patch('viajes/{viaje}/gr-fisica', [ContabilidadController::class, 'marcarGrFisica'])
        ->name('contabilidad.gr-fisica');
    // GR que se emitió pero no se cobra (una cajita que viajó con la carga).
    Route::patch('viajes/{viaje}/no-facturable', [ContabilidadController::class, 'marcarNoFacturable'])
        ->name('contabilidad.no-facturable');
    // Sacar un solo viaje de su factura, sin anular la factura entera.
    Route::delete('facturas/{factura}/viajes/{viaje}', [FacturaController::class, 'desvincular'])
        ->name('facturas.desvincular');
    // Los retornos vacíos que se cobran: se facturan juntos, aparte del flete.
    Route::get('contabilidad/retornos-vacios', [RetornoVacioController::class, 'index'])->name('retornos-vacios.index');
    Route::post('contabilidad/retornos-vacios/factura', [RetornoVacioController::class, 'facturar'])->name('retornos-vacios.facturar');
    Route::delete('contabilidad/retornos-vacios/{retorno}/factura', [RetornoVacioController::class, 'sacarDeLaFactura'])->name('retornos-vacios.sacar');

    // Qué unidades salen con carga particular cada día. Se carga antes de
    // que exista la GR, así que no se deduce de `viajes`.
    // Taller: la bandeja de tickets por revisar y el apto o no apto de salida.
    Route::get('taller', [TallerController::class, 'index'])->name('taller.index');
    Route::post('vueltas/{vuelta}/revision-taller', [TallerController::class, 'store'])->name('taller.store');
    Route::post('taller/solicitudes', [SolicitudTrabajoController::class, 'store'])->name('taller.solicitudes.store');

    // La pantalla del mecánico: solo sus órdenes asignadas, paso a paso.
    Route::get('mis-ordenes', [MisOrdenesController::class, 'index'])->name('mis-ordenes.index');
    Route::get('mis-ordenes/{orden}', [MisOrdenesController::class, 'show'])->name('mis-ordenes.show');
    Route::post('mis-ordenes/{orden}/iniciar', [MisOrdenesController::class, 'iniciar'])->name('mis-ordenes.iniciar');
    Route::post('mis-ordenes/{orden}/terminar', [MisOrdenesController::class, 'terminar'])->name('mis-ordenes.terminar');
    Route::post('mis-ordenes/{orden}/fotos', [MisOrdenesController::class, 'fotos'])->name('mis-ordenes.fotos.store');
    Route::delete('mis-ordenes/{orden}/fotos/{foto}', [MisOrdenesController::class, 'eliminarFoto'])->name('mis-ordenes.fotos.destroy');
    Route::post('mis-ordenes/{orden}/enviar', [MisOrdenesController::class, 'enviar'])->name('mis-ordenes.enviar');
    Route::post('mis-ordenes/{orden}/tareas', [MisOrdenesController::class, 'agregarTarea'])->name('mis-ordenes.tareas.store');
    Route::delete('mis-ordenes/{orden}/tareas/{tarea}', [MisOrdenesController::class, 'quitarTarea'])->name('mis-ordenes.tareas.destroy');
    Route::post('mis-ordenes/{orden}/repuestos', [MisOrdenesController::class, 'pedirRepuesto'])->name('mis-ordenes.repuestos.store');
    Route::delete('mis-ordenes/{orden}/repuestos/{repuesto}', [MisOrdenesController::class, 'quitarRepuesto'])->name('mis-ordenes.repuestos.destroy');
    Route::post('mis-ordenes/{orden}/tareas/{tarea}', [MisOrdenesController::class, 'marcarTarea'])->name('mis-ordenes.tareas.marcar');

    // Abastecimiento: el tablero con lo autorizado a cada ticket (la
    // tarjeta confirmada de cada tramo), el combustible autorizado, que se
    // anula y nunca se borra, y el despacho real del voucher; aparte, la
    // pizarra de dotaciones y la conciliación del mes.
    Route::get('abastecimiento', [AbastecimientoController::class, 'index'])->name('abastecimiento.index');
    Route::get('abastecimiento/conciliacion', [ConciliacionCombustibleController::class, 'index'])->name('abastecimiento.conciliacion');
    Route::post('abastecimiento', [AbastecimientoController::class, 'store'])->name('abastecimiento.store');
    Route::post('abastecimiento/{abastecimiento}/anular', [AbastecimientoController::class, 'anular'])->name('abastecimiento.anular');
    Route::put('abastecimiento/{abastecimiento}', [AbastecimientoController::class, 'update'])->whereNumber('abastecimiento')->name('abastecimiento.update');
    Route::put('abastecimiento/{abastecimiento}/precio', [AbastecimientoController::class, 'precio'])->name('abastecimiento.precio');
    Route::put('abastecimiento/{abastecimiento}/despacho', [AbastecimientoController::class, 'despacho'])->name('abastecimiento.despacho');
    Route::post('rutas-vuelta/{rutaVuelta}/variante', [AbastecimientoController::class, 'elegirVariante'])->name('abastecimiento.variante');

    // El catálogo de rutas: el recorrido y la dotación de cada tramo
    // estándar. Lo que se elige al programar y lo que abastecimiento ejecuta.
    // Galones por tramo: antes que rutas/{ruta}, que si no se lo toma.
    Route::get('rutas/tramos', [GalonesPorTramoController::class, 'index'])->name('rutas.tramos');
    Route::put('rutas/tramos', [GalonesPorTramoController::class, 'guardar'])->name('rutas.tramos.guardar');
    Route::get('rutas', [RutaController::class, 'index'])->name('rutas.index');
    Route::post('rutas', [RutaController::class, 'store'])->name('rutas.store');
    Route::put('rutas/{ruta}', [RutaController::class, 'update'])->name('rutas.update');
    Route::delete('rutas/{ruta}', [RutaController::class, 'destroy'])->name('rutas.destroy');
    // Los viáticos de cada ticket: se depositan, se corrigen y se anulan;
    // nunca se borran.
    Route::post('abastecimiento/viaticos', [ViaticoController::class, 'store'])->name('viaticos.store');
    Route::put('abastecimiento/viaticos/{viatico}', [ViaticoController::class, 'update'])->name('viaticos.update');
    Route::post('abastecimiento/viaticos/{viatico}/anular', [ViaticoController::class, 'anular'])->name('viaticos.anular');
    Route::get('abastecimiento/configuracion', [ConfiguracionAbastecimientoController::class, 'index'])
        ->name('abastecimiento.configuracion');
    Route::put('abastecimiento/capacidades', [ConfiguracionAbastecimientoController::class, 'guardarCapacidades'])
        ->name('abastecimiento.capacidades');
    Route::post('abastecimiento/puntos', [ConfiguracionAbastecimientoController::class, 'storePunto'])
        ->name('abastecimiento.puntos.store');
    Route::put('abastecimiento/puntos/{punto}', [ConfiguracionAbastecimientoController::class, 'updatePunto'])
        ->name('abastecimiento.puntos.update');
    Route::delete('abastecimiento/puntos/{punto}', [ConfiguracionAbastecimientoController::class, 'destroyPunto'])
        ->name('abastecimiento.puntos.destroy');

    // La configuración de la programación: destinos de la carga particular
    // y palabras de cada zona. Antes que las rutas con
    // {vuelta} para que «configuracion» no se lea como una vuelta.
    Route::get('vueltas/configuracion', [ConfiguracionProgramacionController::class, 'index'])
        ->name('programacion.configuracion');
    Route::post('vueltas/configuracion/destinos', [ConfiguracionProgramacionController::class, 'storeDestino'])
        ->name('programacion.destinos.store');
    Route::put('vueltas/configuracion/destinos/{destino}', [ConfiguracionProgramacionController::class, 'updateDestino'])
        ->name('programacion.destinos.update');
    Route::delete('vueltas/configuracion/destinos/{destino}', [ConfiguracionProgramacionController::class, 'destroyDestino'])
        ->name('programacion.destinos.destroy');
    Route::post('vueltas/configuracion/palabras', [ConfiguracionProgramacionController::class, 'storePalabra'])
        ->name('programacion.palabras.store');
    Route::delete('vueltas/configuracion/palabras/{palabra}', [ConfiguracionProgramacionController::class, 'destroyPalabra'])
        ->name('programacion.palabras.destroy');

    // Las GR por asignar: ninguna cae sola en un ticket. Quien programa la
    // asigna (o la marca sin ticket, con motivo) y la puede volver a sacar.
    Route::get('vueltas/guias', [GuiaPorAsignarController::class, 'index'])->name('vueltas.guias');
    Route::post('viajes/{viaje}/ticket', [GuiaPorAsignarController::class, 'asignar'])->name('viajes.ticket.asignar');
    Route::delete('viajes/{viaje}/ticket', [GuiaPorAsignarController::class, 'quitar'])->name('viajes.ticket.quitar');
    Route::post('viajes/{viaje}/sin-ticket', [GuiaPorAsignarController::class, 'sinTicket'])->name('viajes.sinTicket');
    Route::delete('viajes/{viaje}/sin-ticket', [GuiaPorAsignarController::class, 'devolver'])->name('viajes.sinTicket.devolver');

    // El ticket de cada unidad: ida y vuelta, programado por una persona.
    Route::get('vueltas', [VueltaController::class, 'index'])->name('vueltas.index');
    Route::get('vueltas/unidades/{vehiculo}', [VueltaController::class, 'unidad'])->name('vueltas.unidad');
    Route::get('vueltas/{vuelta}', [VueltaController::class, 'show'])->whereNumber('vuelta')->name('vueltas.show');
    Route::post('vueltas', [VueltaController::class, 'store'])->name('vueltas.store');
    Route::put('vueltas/{vuelta}', [VueltaController::class, 'update'])->name('vueltas.update');
    Route::delete('vueltas/{vuelta}', [VueltaController::class, 'destroy'])->name('vueltas.destroy');
    Route::post('vueltas/{vuelta}/llegada', [VueltaController::class, 'registrarLlegada'])->name('vueltas.llegada');
    Route::post('vueltas/{vuelta}/adicionales', [AdicionalTramoController::class, 'store'])->name('vueltas.adicionales.store');
    Route::delete('vueltas/{vuelta}/adicionales/{adicional}', [AdicionalTramoController::class, 'destroy'])->name('vueltas.adicionales.destroy');
    // «Regresa vacía»: el retorno vacío que se cobra nace en el ticket.
    Route::post('vueltas/{vuelta}/retornos-vacios', [RetornoVacioController::class, 'store'])->name('vueltas.retornos-vacios.store');
    Route::delete('vueltas/{vuelta}/retornos-vacios/{retorno}', [RetornoVacioController::class, 'destroy'])->name('vueltas.retornos-vacios.destroy');
    Route::post('vueltas/{vuelta}/cerrar', [VueltaController::class, 'cerrar'])->name('vueltas.cerrar');
    Route::post('vueltas/{vuelta}/reabrir', [VueltaController::class, 'reabrir'])->name('vueltas.reabrir');
    Route::post('vueltas/{vuelta}/revisado', [VueltaController::class, 'revisado'])->name('vueltas.revisado');
    Route::post('vueltas/{vuelta}/aviso', [VueltaController::class, 'avisarConductor'])->name('vueltas.aviso');
    Route::post('vueltas/{vuelta}/aviso-area/{area}', [VueltaController::class, 'avisarArea'])->name('vueltas.avisoArea');

    // La pantalla de salidas de antes: quien la tenga en favoritos llega a
    // los tickets.
    Route::redirect('programacion', '/vueltas');

    // Mantenimiento: el semáforo de la flota, el km que se anota al llegar a
    // base y las órdenes de taller. `ordenes/crear` va antes que
    // `ordenes/{orden}` para no leerse como una orden.
    Route::get('mantenimiento', [MantenimientoController::class, 'index'])->name('mantenimiento.index');
    Route::get('mantenimiento/preventivo', [MantenimientoController::class, 'preventivo'])
        ->name('mantenimiento.preventivo');
    Route::get('mantenimiento/unidades/{vehiculo}', [MantenimientoController::class, 'show'])
        ->name('mantenimiento.show');
    Route::post('mantenimiento/kilometrajes', [LecturaKilometrajeController::class, 'store'])
        ->name('mantenimiento.kilometrajes.store');
    Route::delete('mantenimiento/kilometrajes/{lectura}', [LecturaKilometrajeController::class, 'destroy'])
        ->name('mantenimiento.kilometrajes.destroy');
    Route::get('mantenimiento/ordenes', [OrdenTrabajoController::class, 'index'])
        ->name('mantenimiento.ordenes.index');
    Route::get('mantenimiento/ordenes/crear', [OrdenTrabajoController::class, 'create'])
        ->name('mantenimiento.ordenes.create');
    Route::post('mantenimiento/ordenes', [OrdenTrabajoController::class, 'store'])
        ->name('mantenimiento.ordenes.store');
    Route::get('mantenimiento/ordenes/{orden}/editar', [OrdenTrabajoController::class, 'edit'])
        ->name('mantenimiento.ordenes.edit');
    Route::get('mantenimiento/ordenes/{orden}/informe', [OrdenTrabajoController::class, 'informe'])
        ->name('mantenimiento.ordenes.informe');
    Route::post('mantenimiento/ordenes/{orden}/pedidos', [OrdenTrabajoController::class, 'ligarPedido'])
        ->name('mantenimiento.ordenes.pedidos.ligar');
    Route::post('mantenimiento/ordenes/{orden}/gastos', [GastoOrdenController::class, 'store'])
        ->name('mantenimiento.ordenes.gastos.store');
    Route::delete('mantenimiento/ordenes/{orden}/gastos/{gasto}', [GastoOrdenController::class, 'destroy'])
        ->name('mantenimiento.ordenes.gastos.destroy');
    // PUT con fotos: llega como POST con `_method`, porque PHP no lee
    // archivos de un PUT multipart.
    Route::put('mantenimiento/ordenes/{orden}', [OrdenTrabajoController::class, 'update'])
        ->name('mantenimiento.ordenes.update');
    Route::post('mantenimiento/ordenes/{orden}/anular', [OrdenTrabajoController::class, 'anular'])
        ->name('mantenimiento.ordenes.anular');
    Route::post('mantenimiento/ordenes/{orden}/observar', [OrdenTrabajoController::class, 'observar'])
        ->name('mantenimiento.ordenes.observar');
    Route::post('mantenimiento/ordenes/{orden}/aprobar-requerimiento', [OrdenTrabajoController::class, 'aprobarRequerimiento'])
        ->name('mantenimiento.ordenes.requerimiento.aprobar');
    Route::post('mantenimiento/ordenes/{orden}/devolver-requerimiento', [OrdenTrabajoController::class, 'devolverRequerimiento'])
        ->name('mantenimiento.ordenes.requerimiento.devolver');
    Route::post('mantenimiento/ordenes/{orden}/repuestos', [OrdenTrabajoController::class, 'agregarRepuesto'])
        ->name('mantenimiento.ordenes.repuestos.store');
    Route::post('mantenimiento/ordenes/{orden}/repuestos/{repuesto}/catalogo', [OrdenTrabajoController::class, 'pasarAlCatalogo'])
        ->name('mantenimiento.ordenes.repuestos.catalogo');
    Route::post('mantenimiento/ordenes/{orden}/repuestos/{repuesto}/aprobar', [OrdenTrabajoController::class, 'aprobarRepuesto'])
        ->name('mantenimiento.ordenes.repuestos.aprobar');
    Route::delete('mantenimiento/ordenes/{orden}/repuestos/{repuesto}', [OrdenTrabajoController::class, 'quitarRepuesto'])
        ->name('mantenimiento.ordenes.repuestos.destroy');
    Route::post('mantenimiento/ordenes/{orden}/rechazar', [OrdenTrabajoController::class, 'rechazar'])
        ->name('mantenimiento.ordenes.rechazar');
    Route::delete('mantenimiento/ordenes/{orden}/fotos/{foto}', [OrdenTrabajoController::class, 'eliminarFoto'])
        ->name('mantenimiento.ordenes.fotos.destroy');
    Route::get('mantenimiento/llantas', [LlantaController::class, 'index'])
        ->name('mantenimiento.llantas.index');
    // Antes que `{vehiculo}`: los lotes del almacén, el buscador y la ficha.
    Route::get('mantenimiento/llantas/almacen', [LlantaAlmacenController::class, 'index'])
        ->name('mantenimiento.llantas.almacen');
    Route::post('mantenimiento/llantas/almacen', [LlantaAlmacenController::class, 'store'])
        ->name('mantenimiento.llantas.almacen.store');
    Route::delete('mantenimiento/llantas/almacen/{llanta}', [LlantaAlmacenController::class, 'destroy'])
        ->name('mantenimiento.llantas.almacen.destroy');
    Route::get('mantenimiento/llantas/buscar', [LlantaAlmacenController::class, 'buscar'])
        ->name('mantenimiento.llantas.buscar');
    Route::get('mantenimiento/llantas/ficha/{llanta}', [LlantaAlmacenController::class, 'ficha'])
        ->name('mantenimiento.llantas.ficha');
    Route::get('mantenimiento/llantas/{vehiculo}', [LlantaController::class, 'show'])
        ->name('mantenimiento.llantas.show');
    Route::post('mantenimiento/llantas/{vehiculo}/movimientos', [LlantaController::class, 'store'])
        ->name('mantenimiento.llantas.store');
    Route::post('mantenimiento/llantas/{vehiculo}/mediciones', [LlantaController::class, 'medir'])
        ->name('mantenimiento.llantas.medir');
    Route::put('mantenimiento/llantas/montadas/{llanta}', [LlantaController::class, 'update'])
        ->name('mantenimiento.llantas.update');
    Route::put('mantenimiento/llantas/movimientos/{movimiento}', [LlantaController::class, 'corregirMovimiento'])
        ->name('mantenimiento.llantas.movimientos.update');
    Route::delete('mantenimiento/llantas/movimientos/{movimiento}', [LlantaController::class, 'eliminarMovimiento'])
        ->name('mantenimiento.llantas.movimientos.destroy');
    Route::put('mantenimiento/llantas-parametros', [LlantaController::class, 'actualizarParametros'])
        ->name('mantenimiento.llantas.parametros.update');
    Route::get('mantenimiento/equipamiento', [EquipamientoCarretaController::class, 'index'])
        ->name('mantenimiento.equipamiento.index');
    Route::put('mantenimiento/equipamiento/catalogo', [EquipamientoCarretaController::class, 'actualizarCatalogo'])
        ->name('mantenimiento.equipamiento.catalogo');
    Route::get('mantenimiento/equipamiento/{vehiculo}', [EquipamientoCarretaController::class, 'show'])
        ->name('mantenimiento.equipamiento.show');
    Route::get('mantenimiento/equipamiento/{vehiculo}/levantamiento', [EquipamientoCarretaController::class, 'levantamiento'])
        ->name('mantenimiento.equipamiento.levantamiento');
    Route::post('mantenimiento/equipamiento/{vehiculo}/conteos', [EquipamientoCarretaController::class, 'store'])
        ->name('mantenimiento.equipamiento.store');
    Route::delete('mantenimiento/equipamiento/conteos/{conteo}', [EquipamientoCarretaController::class, 'destroy'])
        ->name('mantenimiento.equipamiento.destroy');
    Route::get('mantenimiento/equipamiento/conteos/{conteo}/acta', [ActaEquipamientoController::class, 'acta'])
        ->name('mantenimiento.equipamiento.conteos.acta');
    Route::post('mantenimiento/equipamiento/conteos/{conteo}/acta-firmada', [ActaEquipamientoController::class, 'firmada'])
        ->name('mantenimiento.equipamiento.conteos.firmada');
    Route::get('mantenimiento/equipamiento/{vehiculo}/reporte', [ActaEquipamientoController::class, 'reporte'])
        ->name('mantenimiento.equipamiento.reporte');
    Route::post('mantenimiento/equipamiento/{vehiculo}/acople', [AcopleController::class, 'store'])
        ->name('mantenimiento.equipamiento.acople.store');
    Route::post('mantenimiento/equipamiento/{vehiculo}/traslados', [EquipamientoCarretaController::class, 'trasladar'])
        ->name('mantenimiento.equipamiento.traslados.store');
    Route::post('mantenimiento/equipamiento/{vehiculo}/bajas', [EquipamientoCarretaController::class, 'darDeBaja'])
        ->name('mantenimiento.equipamiento.bajas.store');
    Route::post('mantenimiento/equipamiento/{vehiculo}/reingresos', [EquipamientoCarretaController::class, 'reingresar'])
        ->name('mantenimiento.equipamiento.reingresos.store');
    Route::put('mantenimiento/equipamiento/{vehiculo}/vencimientos', [EquipamientoCarretaController::class, 'vencimiento'])
        ->name('mantenimiento.equipamiento.vencimientos.update');
    Route::post('mantenimiento/equipamiento/{vehiculo}/piezas', [PiezaEquipamientoController::class, 'store'])
        ->name('mantenimiento.equipamiento.piezas.store');
    Route::post('mantenimiento/equipamiento/{vehiculo}/cambios', [PiezaEquipamientoController::class, 'cambiar'])
        ->name('mantenimiento.equipamiento.cambios.store');
    Route::post('mantenimiento/equipamiento/piezas/{pieza}/recargas', [PiezaEquipamientoController::class, 'recargar'])
        ->name('mantenimiento.equipamiento.piezas.recargas.store');
    Route::put('mantenimiento/equipamiento/piezas/{pieza}', [PiezaEquipamientoController::class, 'update'])
        ->name('mantenimiento.equipamiento.piezas.update');
    Route::post('mantenimiento/equipamiento/{vehiculo}/reposiciones', [ReposicionEquipamientoController::class, 'store'])
        ->name('mantenimiento.equipamiento.reposiciones.store');
    Route::delete('mantenimiento/equipamiento/reposiciones/{reposicion}', [ReposicionEquipamientoController::class, 'destroy'])
        ->name('mantenimiento.equipamiento.reposiciones.destroy');
    Route::post('mantenimiento/equipamiento/movimientos/{movimiento}/anular', [EquipamientoCarretaController::class, 'anularMovimiento'])
        ->name('mantenimiento.equipamiento.movimientos.anular');
    Route::get('mantenimiento/planes/{plan}/editar', [PlanMantenimientoController::class, 'edit'])
        ->name('mantenimiento.planes.edit');
    Route::put('mantenimiento/planes/{plan}', [PlanMantenimientoController::class, 'update'])
        ->name('mantenimiento.planes.update');

    // Vales de gasto: cualquier área pide, gerencia aprueba. No pasan por
    // el almacén. Las rutas fijas (`categorias`) van antes que las de un vale.
    // La bandeja de gerencia: compras y vales de gasto por aprobar o pagar.
    Route::get('aprobaciones', [AprobacionesController::class, 'index'])->name('aprobaciones.index');

    // El registro de compras y gastos: todo lo pedido, con lo pagado y lo
    // que se debe. La ruta fija (`exportar`) va primero.
    Route::get('compras-y-gastos/exportar', [ComprasYGastosController::class, 'exportar'])->name('compras-gastos.exportar');
    Route::get('compras-y-gastos', [ComprasYGastosController::class, 'index'])->name('compras-gastos.index');

    Route::prefix('gastos')->name('gastos.')->group(function () {
        Route::get('/', [ValeGastoController::class, 'index'])->name('index');
        Route::post('/', [ValeGastoController::class, 'store'])->name('store');
        Route::post('categorias', [CategoriaGastoController::class, 'store'])->name('categorias.store');
        Route::put('categorias/{categoria}', [CategoriaGastoController::class, 'update'])->name('categorias.update');
        Route::get('ruc/{ruc}', [ValeGastoController::class, 'consultarRuc'])->middleware('throttle:30,1')->name('ruc');
        Route::get('{vale}', [ValeGastoController::class, 'show'])->name('show');
        Route::post('{vale}/aprobar', [ValeGastoController::class, 'aprobar'])->name('aprobar');
        Route::post('{vale}/rechazar', [ValeGastoController::class, 'rechazar'])->name('rechazar');
        Route::post('{vale}/anular', [ValeGastoController::class, 'anular'])->name('anular');
        Route::post('{vale}/corregir', [ValeGastoController::class, 'corregir'])->name('corregir');
        Route::post('{vale}/rebajar', [ValeGastoController::class, 'rebajar'])->name('rebajar');
        Route::post('{vale}/pagar', [ValeGastoController::class, 'pagar'])->name('pagar');
        Route::post('{vale}/proveedor', [ValeGastoController::class, 'ponerProveedor'])->name('proveedor');
        Route::get('{vale}/pdf', [ValeGastoController::class, 'pdf'])->name('pdf');
        Route::get('{vale}/archivos/{archivo}', [ValeGastoController::class, 'archivo'])->name('archivo');
    });

    // Almacén del taller: el stock, el catálogo, lo que entra (compras y
    // devoluciones), lo que sale (vales) y los conteos. Las rutas fijas
    // (`crear`, `exportar`) van antes que las de un documento.
    Route::prefix('almacen')->name('almacen.')->group(function () {
        Route::get('/', [AlmacenController::class, 'index'])->name('index');
        Route::get('stock/exportar', [AlmacenController::class, 'exportar'])->name('exportar');
        Route::get('kardex/exportar', [ArticuloController::class, 'exportarKardexGeneral'])->name('kardex.exportar');

        Route::get('articulos/crear', [ArticuloController::class, 'create'])->name('articulos.create');
        Route::post('articulos', [ArticuloController::class, 'store'])->name('articulos.store');
        Route::get('articulos/{articulo}', [ArticuloController::class, 'show'])->name('articulos.show');
        Route::get('articulos/{articulo}/editar', [ArticuloController::class, 'edit'])->name('articulos.edit');
        Route::put('articulos/{articulo}', [ArticuloController::class, 'update'])->name('articulos.update');
        Route::get('articulos/{articulo}/kardex', [ArticuloController::class, 'exportarKardex'])->name('articulos.kardex');

        Route::get('configuracion', [ConfiguracionAlmacenController::class, 'index'])->name('configuracion');
        Route::post('configuracion/categorias', [ConfiguracionAlmacenController::class, 'crearCategoria'])->name('categorias.store');
        Route::put('configuracion/categorias/{categoria}', [ConfiguracionAlmacenController::class, 'renombrarCategoria'])->name('categorias.update');
        Route::delete('configuracion/categorias/{categoria}', [ConfiguracionAlmacenController::class, 'quitarCategoria'])->name('categorias.destroy');
        Route::post('configuracion/ubicaciones', [ConfiguracionAlmacenController::class, 'crearUbicacion'])->name('ubicaciones.store');
        Route::put('configuracion/ubicaciones/{ubicacion}', [ConfiguracionAlmacenController::class, 'editarUbicacion'])->name('ubicaciones.update');
        Route::delete('configuracion/ubicaciones/{ubicacion}', [ConfiguracionAlmacenController::class, 'quitarUbicacion'])->name('ubicaciones.destroy');
        Route::put('configuracion/minimos', [ConfiguracionAlmacenController::class, 'guardarMinimos'])->name('minimos.update');

        Route::get('proveedores', [ProveedorController::class, 'index'])->name('proveedores.index');
        Route::get('proveedores/sunat/{ruc}', [ProveedorController::class, 'consultarRuc'])->middleware('throttle:30,1')->name('proveedores.sunat');
        Route::post('proveedores', [ProveedorController::class, 'store'])->name('proveedores.store');
        Route::get('proveedores/{proveedor}', [ProveedorController::class, 'show'])->name('proveedores.show');
        Route::put('proveedores/{proveedor}', [ProveedorController::class, 'update'])->name('proveedores.update');

        Route::get('ingresos', [IngresoAlmacenController::class, 'index'])->name('ingresos.index');
        Route::get('ingresos/crear', [IngresoAlmacenController::class, 'create'])->name('ingresos.create');
        Route::post('ingresos', [IngresoAlmacenController::class, 'store'])->name('ingresos.store');
        Route::get('ingresos/{ingreso}', [IngresoAlmacenController::class, 'show'])->name('ingresos.show');
        Route::get('ingresos/{ingreso}/comprobante', [IngresoAlmacenController::class, 'comprobante'])->name('ingresos.comprobante');
        Route::post('ingresos/{ingreso}/comprobante', [IngresoAlmacenController::class, 'reemplazarComprobante'])->name('ingresos.comprobante.update');
        Route::post('ingresos/{ingreso}/completar', [IngresoAlmacenController::class, 'completar'])->name('ingresos.completar');
        Route::post('ingresos/{ingreso}/anular', [IngresoAlmacenController::class, 'anular'])->name('ingresos.anular');

        // Recargas de extintores: lo que espera recarga se envía a un
        // proveedor y al volver queda listo para entregar.
        Route::get('recargas', [RecargaEquipamientoController::class, 'index'])->name('recargas.index');
        Route::post('recargas', [RecargaEquipamientoController::class, 'store'])->name('recargas.store');
        Route::post('recargas/{recarga}/recibir', [RecargaEquipamientoController::class, 'recibir'])->name('recargas.recibir');
        Route::delete('recargas/{recarga}', [RecargaEquipamientoController::class, 'destroy'])->name('recargas.destroy');

        Route::get('salidas', [SalidaAlmacenController::class, 'index'])->name('salidas.index');
        Route::get('salidas/crear', [SalidaAlmacenController::class, 'create'])->name('salidas.create');
        Route::post('salidas', [SalidaAlmacenController::class, 'store'])->name('salidas.store');
        Route::get('salidas/{salida}', [SalidaAlmacenController::class, 'show'])->name('salidas.show');
        Route::post('salidas/{salida}/devolver', [SalidaAlmacenController::class, 'devolver'])->name('salidas.devolver');
        Route::post('salidas/{salida}/anular', [SalidaAlmacenController::class, 'anular'])->name('salidas.anular');

        // Vales de compra: se piden, gerencia los aprueba y la compra entra
        // al almacén nombrando su vale.
        Route::get('compras', [ValeCompraController::class, 'index'])->name('compras.index');
        Route::get('compras/crear', [ValeCompraController::class, 'create'])->name('compras.create');
        Route::post('compras', [ValeCompraController::class, 'store'])->name('compras.store');
        Route::get('compras/{vale}', [ValeCompraController::class, 'show'])->name('compras.show');
        Route::get('compras/{vale}/editar', [ValeCompraController::class, 'edit'])->name('compras.edit');
        // PUT con cotizaciones adjuntas: llega como POST con `_method`.
        Route::put('compras/{vale}', [ValeCompraController::class, 'update'])->name('compras.update');
        Route::post('compras/{vale}/aprobar', [ValeCompraController::class, 'aprobar'])->name('compras.aprobar');
        Route::post('compras/{vale}/rechazar', [ValeCompraController::class, 'rechazar'])->name('compras.rechazar');
        Route::post('compras/{vale}/anular', [ValeCompraController::class, 'anular'])->name('compras.anular');
        Route::post('compras/{vale}/rebajar', [ValeCompraController::class, 'rebajar'])->name('compras.rebajar');
        Route::post('compras/{vale}/parciales', [ValeCompraController::class, 'parciales'])->name('compras.parciales');
        Route::post('compras/{vale}/servicios/{detalle}', [ValeCompraController::class, 'confirmarServicio'])->name('compras.servicios.confirmar');
        Route::post('compras/{vale}/recibir', [ValeCompraController::class, 'recibir'])->name('compras.recibir');
        Route::post('compras/{vale}/pagos', [PagoCompraController::class, 'store'])->name('compras.pagos.store');
        Route::post('compras/{vale}/pagos/{pago}/anular', [PagoCompraController::class, 'anular'])->name('compras.pagos.anular');
        Route::get('compras/{vale}/pdf', [ValeCompraController::class, 'pdf'])->name('compras.pdf');
        Route::get('compras/{vale}/archivos/{archivo}', [ValeCompraController::class, 'archivo'])->name('compras.archivo');

        Route::get('inventarios', [InventarioAlmacenController::class, 'index'])->name('inventarios.index');
        Route::post('inventarios', [InventarioAlmacenController::class, 'store'])->name('inventarios.store');
        Route::get('inventarios/{inventario}', [InventarioAlmacenController::class, 'show'])->name('inventarios.show');
        Route::post('inventarios/{inventario}/lineas', [InventarioAlmacenController::class, 'guardarLinea'])->name('inventarios.lineas.store');
        Route::delete('inventarios/{inventario}/lineas/{detalle}', [InventarioAlmacenController::class, 'quitarLinea'])->name('inventarios.lineas.destroy');
        Route::post('inventarios/{inventario}/cerrar', [InventarioAlmacenController::class, 'cerrar'])->name('inventarios.cerrar');
        Route::post('inventarios/{inventario}/anular', [InventarioAlmacenController::class, 'anular'])->name('inventarios.anular');
    });

    Route::get('asistencia', [AsistenciaController::class, 'index'])->name('asistencia.index');
    Route::patch('asistencia/{conductor}', [AsistenciaController::class, 'marcar'])->name('asistencia.marcar');
    Route::patch('asistencia/{conductor}/dias-debidos', [AsistenciaController::class, 'actualizarDiasDebidos'])
        ->name('asistencia.diasDebidos');
    Route::patch('asistencia/{conductor}/notas', [AsistenciaController::class, 'actualizarNotas'])
        ->name('asistencia.notas');
    Route::delete('asistencia/{asistencia}', [AsistenciaController::class, 'destroy'])->name('asistencia.destroy');

    // Configuración del sistema: vive bajo /settings, junto a la cuenta
    // propia. Los nombres de ruta no cambian; las URL viejas redirigen.
    Route::prefix('settings')->group(function () {
        Route::resource('usuarios', UserController::class)
            ->parameters(['usuarios' => 'user'])
            ->except(['show', 'destroy']);
        // Nadie se borra: se da de baja y se puede reactivar.
        Route::post('usuarios/{user}/baja', [UserController::class, 'darDeBaja'])->name('usuarios.baja');
        Route::post('usuarios/{user}/reactivar', [UserController::class, 'reactivar'])->name('usuarios.reactivar');
        Route::put('usuarios/{user}/password', [UserController::class, 'updatePassword'])
            ->name('usuarios.password.update');

        Route::get('roles', [RolController::class, 'index'])->name('roles.index');
        Route::post('roles', [RolController::class, 'store'])->name('roles.store');
        Route::put('roles/{rol}', [RolController::class, 'update'])->name('roles.update');
        Route::delete('roles/{rol}', [RolController::class, 'destroy'])->name('roles.destroy');

        Route::get('historial', [HistorialController::class, 'index'])->name('historial.index');
        Route::get('whatsapp', [WhatsappController::class, 'index'])->name('whatsapp.index');
        Route::post('whatsapp/vincular', [WhatsappController::class, 'vincular'])->name('whatsapp.vincular');
        Route::post('whatsapp/probar', [WhatsappController::class, 'probar'])->name('whatsapp.probar');
        Route::post('whatsapp/desvincular', [WhatsappController::class, 'desvincular'])->name('whatsapp.desvincular');
        Route::put('whatsapp/oficina', [WhatsappController::class, 'actualizarOficina'])->name('whatsapp.oficina');
        Route::put('whatsapp/recordatorio', [WhatsappController::class, 'actualizarRecordatorio'])->name('whatsapp.recordatorio');
        Route::put('whatsapp/usuarios/{usuario}/celular', [WhatsappController::class, 'actualizarCelular'])->name('whatsapp.usuarios.celular');
        Route::post('whatsapp/areas', [AreaAvisoController::class, 'store'])->name('whatsapp.areas.store');
        Route::put('whatsapp/areas/{area}', [AreaAvisoController::class, 'update'])->name('whatsapp.areas.update');
        Route::delete('whatsapp/areas/{area}', [AreaAvisoController::class, 'destroy'])->name('whatsapp.areas.destroy');

        Route::get('alertas', [ConfiguracionAlertaController::class, 'index'])->name('alertas.configuracion');
        Route::put('alertas/{tipo}', [ConfiguracionAlertaController::class, 'update'])->name('alertas.configuracion.update');
        Route::post('alertas/{tipo}/probar', [ConfiguracionAlertaController::class, 'probar'])->name('alertas.configuracion.probar');
    });

    // La bandeja de alertas de cada quien: sin permiso, cada uno ve las suyas.
    Route::get('alertas', [AlertaController::class, 'index'])->name('alertas.index');
    Route::get('alertas/campanita', [AlertaController::class, 'sondearCampanita'])->name('alertas.campanita');
    Route::post('alertas/leidas', [AlertaController::class, 'leerTodas'])->name('alertas.leidas');
    Route::post('alertas/{alerta}/abrir', [AlertaController::class, 'abrir'])->name('alertas.abrir');

    Route::redirect('usuarios', '/settings/usuarios');
    Route::redirect('roles', '/settings/roles');
    Route::redirect('whatsapp', '/settings/whatsapp');

    Route::get('tractos', [VehiculoController::class, 'tractos'])->name('tractos.index');
    Route::get('carretas', [VehiculoController::class, 'carretas'])->name('carretas.index');

    // Antes del resource: si no, `vehiculos/{vehiculo}` se queda con la ruta.
    Route::get('vehiculos/reporte-documental', [VehiculoController::class, 'reporteDocumental'])
        ->name('vehiculos.reporte-documental');

    Route::resource('vehiculos', VehiculoController::class)->except(['index']);

    Route::scopeBindings()->group(function () {
        Route::get('vehiculos/{vehiculo}/documentos', [VehiculoDocumentoController::class, 'index'])
            ->name('vehiculos.documentos.index');
        Route::post('vehiculos/{vehiculo}/documentos', [VehiculoDocumentoController::class, 'store'])
            ->name('vehiculos.documentos.store');
        Route::patch('vehiculos/{vehiculo}/documentos/{documento}/vencimiento', [VehiculoDocumentoController::class, 'actualizarVencimiento'])
            ->name('vehiculos.documentos.vencimiento');
        Route::delete('vehiculos/{vehiculo}/documentos/{documento}', [VehiculoDocumentoController::class, 'destroy'])
            ->name('vehiculos.documentos.destroy');
    });
});

require __DIR__.'/settings.php';
