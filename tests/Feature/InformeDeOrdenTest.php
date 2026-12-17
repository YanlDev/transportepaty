<?php

use App\Enums\EstadoOrdenTrabajo;
use App\Enums\EstadoValeCompra;
use App\Enums\TipoVehiculo;
use App\Models\Acople;
use App\Models\Conductor;
use App\Models\GastoOrden;
use App\Models\OrdenTrabajo;
use App\Models\RepuestoOrden;
use App\Models\TareaOrden;
use App\Models\User;
use App\Models\ValeCompra;
use App\Models\Vehiculo;
use App\Services\InformeDeOrden;
use App\Services\MaterialesDeOrden;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/*
 * El informe en PDF de una orden de trabajo: qué se hizo, quién y a qué
 * hora, los repuestos y las fotos de antes y después.
 */
beforeEach(function (): void {
    Storage::fake('public');

    $this->taller = actorConRol('taller');
    $this->mecanico = actorConRol('mecanico');
    $this->tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto, 'placa' => 'INF-101']);
});

/** Una orden trabajada por el mecánico desde su celular, con sus fotos. */
function ordenTrabajada(Vehiculo $vehiculo, User $mecanico): OrdenTrabajo
{
    $orden = OrdenTrabajo::factory()->create([
        'vehiculo_id' => $vehiculo->id,
        'estado' => EstadoOrdenTrabajo::Pendiente,
        'trabajo' => 'Cambio de zapatas del eje 2',
    ]);
    $orden->mecanicos()->attach($mecanico->id, ['responsable' => true]);
    $tarea = TareaOrden::factory()->create(['orden_trabajo_id' => $orden->id, 'descripcion' => 'Desmontar ruedas del eje 2']);
    RepuestoOrden::factory()->create(['orden_trabajo_id' => $orden->id, 'descripcion' => 'Zapata de freno', 'cantidad' => 4]);

    // 10:30 en Lima son las 15:30 en UTC.
    Carbon::setTestNow('2026-12-16 15:30:00');

    actingAs($mecanico)
        ->post(route('mis-ordenes.iniciar', $orden), ['fotos' => [UploadedFile::fake()->image('antes.jpg', 800, 600)]])
        ->assertSessionHasNoErrors();
    actingAs($mecanico)
        ->post(route('mis-ordenes.tareas.marcar', [$orden, $tarea]), ['hecha' => true])
        ->assertSessionHasNoErrors();
    actingAs($mecanico)
        ->post(route('mis-ordenes.terminar', $orden), ['fotos' => [UploadedFile::fake()->image('despues.jpg', 800, 600)], 'nota' => 'Quedó regulado.', 'diagnostico' => 'Zapatas gastadas por desalineación'])
        ->assertSessionHasNoErrors();

    Carbon::setTestNow();

    return $orden->refresh();
}

it('downloads the work order report as a PDF', function (): void {
    $orden = ordenTrabajada($this->tracto, $this->mecanico);

    $respuesta = actingAs($this->taller)->get(route('mantenimiento.ordenes.informe', $orden))->assertOk();

    expect($respuesta->headers->get('content-type'))->toBe('application/pdf')
        ->and($respuesta->headers->get('content-disposition'))->toContain('informe-'.$orden->numero().'-INF101.pdf')
        ->and($respuesta->getContent())->toStartWith('%PDF');
});

it('says who did each task and when, in Lima time, with the photos', function (): void {
    $orden = ordenTrabajada($this->tracto, $this->mecanico);

    $datos = app(InformeDeOrden::class)->datos($orden, conCostos: false);
    $html = view('pdf.informe-orden', $datos)->render();

    expect($datos['fotos']['antes'])->toHaveCount(1)
        ->and($datos['fotos']['despues'])->toHaveCount(1)
        ->and($datos['costo'])->toBeNull()
        ->and($html)->toContain('Cambio de zapatas del eje 2')
        ->toContain('Desmontar ruedas del eje 2')
        ->toContain($this->mecanico->name)
        ->toContain('16/12/2026 10:30')
        ->toContain('Quedó regulado.')
        ->toContain('Zapatas gastadas por desalineación')
        ->toContain('Antes del mantenimiento')
        ->toContain('Después del mantenimiento')
        ->not->toContain('Costo de la orden');
});

it('keeps the report away from who cannot see maintenance', function (): void {
    $orden = ordenTrabajada($this->tracto, $this->mecanico);

    actingAs($this->mecanico)
        ->get(route('mantenimiento.ordenes.informe', $orden))
        ->assertForbidden();
});

it('takes the start and end typed by the workshop in Lima time and keeps them in UTC', function (): void {
    $orden = OrdenTrabajo::factory()->create(['vehiculo_id' => $this->tracto->id, 'estado' => EstadoOrdenTrabajo::Pendiente]);

    actingAs($this->taller)
        ->put(route('mantenimiento.ordenes.update', $orden), [
            'vehiculo_id' => $this->tracto->id,
            'tipo' => 'correctiva',
            'estado' => 'en_proceso',
            'fecha' => '2026-12-16',
            'trabajo' => 'Cambio de zapatas del eje 2',
            'inicio' => '2026-12-16T10:30',
            'termino' => '2026-12-16T19:45',
        ])
        ->assertSessionHasNoErrors();

    $orden->refresh();

    expect($orden->getRawOriginal('inicio'))->toBe('2026-12-16 15:30:00')
        ->and($orden->getRawOriginal('termino'))->toBe('2026-12-17 00:45:00');

    actingAs($this->taller)
        ->get(route('mantenimiento.ordenes.edit', $orden))
        ->assertInertia(fn (Assert $pagina) => $pagina
            ->where('inicial.inicio', '2026-12-16T10:30')
            ->where('inicial.termino', '2026-12-16T19:45'));

    $datos = app(InformeDeOrden::class)->datos($orden, conCostos: false);

    expect($datos['inicio']->format('d/m/Y H:i'))->toBe('16/12/2026 10:30')
        ->and($datos['termino']->format('d/m/Y H:i'))->toBe('16/12/2026 19:45');
});

it('moves to UTC the times the workshop had typed in Lima time', function (): void {
    $aMano = OrdenTrabajo::factory()->create(['vehiculo_id' => $this->tracto->id, 'inicio' => '2026-12-03 17:00:00', 'termino' => '2026-12-04 10:00:00']);
    $delMecanico = ordenTrabajada($this->tracto, $this->mecanico);

    $migracion = require database_path('migrations/2026_12_16_160307_pasar_a_utc_horas_escritas_de_ordenes_de_trabajo.php');
    $migracion->up();

    expect($aMano->refresh()->getRawOriginal('inicio'))->toBe('2026-12-03 22:00:00')
        ->and($aMano->getRawOriginal('termino'))->toBe('2026-12-04 15:00:00')
        ->and($delMecanico->refresh()->getRawOriginal('inicio'))->toBe('2026-12-16 15:30:00');
});

it('asks for the diagnosis when finishing a corrective order, not a preventive one', function (): void {
    $orden = OrdenTrabajo::factory()->create(['vehiculo_id' => $this->tracto->id, 'estado' => EstadoOrdenTrabajo::EnProceso]);
    $orden->mecanicos()->attach($this->mecanico->id, ['responsable' => true]);

    actingAs($this->mecanico)
        ->post(route('mis-ordenes.terminar', $orden), ['fotos' => [UploadedFile::fake()->image('despues.jpg')]])
        ->assertSessionHasErrors('diagnostico');

    actingAs($this->mecanico)
        ->post(route('mis-ordenes.terminar', $orden), ['fotos' => [UploadedFile::fake()->image('despues.jpg')], 'diagnostico' => 'Manguera de aire rota'])
        ->assertSessionHasNoErrors();

    expect($orden->refresh()->diagnostico)->toBe('Manguera de aire rota')
        ->and($orden->estado)->toBe(EstadoOrdenTrabajo::PorRevisar);
});

it('dates each photo and shows who was driving the unit that day', function (): void {
    $carreta = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Carreta, 'placa' => 'CAR-202']);
    $conductor = Conductor::factory()->create(['nombres' => 'Juan', 'apellidos' => 'Quispe Mamani']);
    Acople::query()->create(['tracto_id' => $this->tracto->id, 'carreta_id' => $carreta->id, 'conductor_id' => $conductor->id, 'desde' => '2026-12-01']);
    $orden = ordenTrabajada($this->tracto, $this->mecanico);
    $orden->update(['fecha' => '2026-12-16']);

    $datos = app(InformeDeOrden::class)->datos($orden->refresh(), conCostos: false);
    $html = view('pdf.informe-orden', $datos)->render();

    expect($datos['fotos']['antes'][0]['hora'])->toBe('16/12/2026 10:30')
        ->and($html)->toContain('CAR202')
        ->toContain('Juan Quispe Mamani');
});

/** Un pedido aprobado con un servicio de tercero, ya atendido y con factura. */
function pedidoDeServicio(?OrdenTrabajo $orden, string $servicio, float $monto): ValeCompra
{
    $vale = ValeCompra::factory()->create([
        'estado' => EstadoValeCompra::Aprobado,
        'orden_trabajo_id' => $orden?->id,
        'total' => $monto,
    ]);
    $vale->detalles()->create([
        'descripcion' => $servicio,
        'es_servicio' => true,
        'cantidad' => 1,
        'precio_unitario' => $monto,
        'total' => $monto,
        'atendido_at' => now(),
        'numero_comprobante' => 'F001-000123',
    ]);

    return $vale;
}

it('lists the contracted services with their invoice and the manual expenses apart', function (): void {
    $orden = ordenTrabajada($this->tracto, $this->mecanico);
    pedidoDeServicio($orden, 'Rectificado de tambor', 350);

    actingAs($this->taller)
        ->post(route('mantenimiento.ordenes.gastos.store', $orden), [
            'descripcion' => 'Soldadura de soporte en ruta',
            'proveedor' => 'Taller El Chino',
            'numero_comprobante' => 'r-55',
            'monto' => '80.50',
            'fecha' => '2026-12-16T14:20',
            'comprobantes' => [UploadedFile::fake()->image('recibo.jpg')],
        ])
        ->assertSessionHasNoErrors();

    $gasto = GastoOrden::query()->sole();

    expect($gasto->numero_comprobante)->toBe('R-55')
        ->and($gasto->getRawOriginal('fecha'))->toBe('2026-12-16 19:20:00')
        ->and($gasto->getMedia('comprobantes'))->toHaveCount(1)
        // La contingencia no es costo de la orden.
        ->and(app(MaterialesDeOrden::class)->costo($orden))->toBe(350.0);

    $datos = app(InformeDeOrden::class)->datos($orden->refresh(), conCostos: true);
    $html = view('pdf.informe-orden', $datos)->render();

    expect($datos['totalGastos'])->toBe(80.5)
        ->and($datos['comprobantes'])->toHaveCount(1)
        ->and($html)->toContain('Servicios contratados')
        ->toContain('Rectificado de tambor')
        ->toContain('F001-000123')
        ->toContain('Gastos adicionales (registro manual)')
        ->toContain('Soldadura de soporte en ruta')
        ->toContain('16/12/2026 14:20');

    actingAs($this->taller)
        ->get(route('mantenimiento.ordenes.edit', $orden))
        ->assertInertia(fn (Assert $pagina) => $pagina
            ->where('materiales.terceros.0.numero_comprobante', 'F001-000123')
            ->where('materiales.gastos.0.descripcion', 'Soldadura de soporte en ruta')
            ->has('materiales.gastos.0.comprobantes', 1));

    actingAs($this->taller)
        ->delete(route('mantenimiento.ordenes.gastos.destroy', [$orden, $gasto]))
        ->assertSessionHasNoErrors();

    expect(GastoOrden::query()->count())->toBe(0);
});

it('does not let the mechanic write manual expenses nor remove one from another order', function (): void {
    $orden = ordenTrabajada($this->tracto, $this->mecanico);
    $otra = OrdenTrabajo::factory()->create(['vehiculo_id' => $this->tracto->id]);
    $ajeno = GastoOrden::factory()->create(['orden_trabajo_id' => $otra->id]);

    actingAs($this->mecanico)
        ->post(route('mantenimiento.ordenes.gastos.store', $orden), ['descripcion' => 'Algo', 'monto' => 10, 'fecha' => '2026-12-16T10:00'])
        ->assertForbidden();

    actingAs($this->taller)
        ->delete(route('mantenimiento.ordenes.gastos.destroy', [$orden, $ajeno]))
        ->assertNotFound();
});

it('links to the order a service request that was made without it', function (): void {
    $orden = ordenTrabajada($this->tracto, $this->mecanico);
    $suelto = pedidoDeServicio(null, 'Cambio de válvula APS', 420);
    $deOtra = pedidoDeServicio(OrdenTrabajo::factory()->create(), 'Otro servicio', 100);

    actingAs($this->taller)
        ->get(route('mantenimiento.ordenes.edit', $orden))
        ->assertInertia(fn (Assert $pagina) => $pagina
            ->has('materiales.pedidos_ligables', 1)
            ->where('materiales.pedidos_ligables.0.id', $suelto->id));

    actingAs($this->taller)
        ->post(route('mantenimiento.ordenes.pedidos.ligar', $orden), ['vale_compra_id' => $deOtra->id])
        ->assertSessionHasErrors('vale_compra_id');

    actingAs($this->taller)
        ->post(route('mantenimiento.ordenes.pedidos.ligar', $orden), ['vale_compra_id' => $suelto->id])
        ->assertSessionHasNoErrors();

    expect($suelto->refresh()->orden_trabajo_id)->toBe($orden->id)
        ->and($suelto->vehiculo_id)->toBe($this->tracto->id)
        ->and(app(MaterialesDeOrden::class)->costo($orden))->toBe(420.0);
});

it('marks the pending tasks as done when the workshop finishes the order from its form', function (): void {
    $orden = OrdenTrabajo::factory()->create([
        'vehiculo_id' => $this->tracto->id,
        'estado' => EstadoOrdenTrabajo::EnProceso,
        'termino' => '2026-12-16 22:00:00',
    ]);
    $orden->mecanicos()->attach($this->mecanico->id, ['responsable' => true]);
    $tarea = TareaOrden::factory()->create(['orden_trabajo_id' => $orden->id, 'descripcion' => 'Revisar válvula APS']);

    actingAs($this->taller)
        ->put(route('mantenimiento.ordenes.update', $orden), [
            'vehiculo_id' => $this->tracto->id,
            'tipo' => $orden->tipo->value,
            'estado' => EstadoOrdenTrabajo::Finalizada->value,
            'fecha' => $orden->fecha->format('Y-m-d'),
            'trabajo' => $orden->trabajo,
            'termino' => '2026-12-16T17:00',
            'diagnostico' => 'Válvula APS con fuga',
            'proximo_mantenimiento' => 'Cambio de válvula APS en 15 días',
            'mecanicos' => [$this->mecanico->id],
            'responsable_id' => $this->mecanico->id,
            'tareas' => [['id' => $tarea->id, 'descripcion' => 'Revisar válvula APS']],
        ])
        ->assertSessionHasNoErrors();

    $tarea->refresh();
    $orden->refresh();

    expect($tarea->hecha_por)->toBe($this->mecanico->id)
        ->and($tarea->registrada_por)->toBe($this->taller->id)
        ->and($tarea->getRawOriginal('hecha_at'))->toBe('2026-12-16 22:00:00')
        ->and($orden->diagnostico)->toBe('Válvula APS con fuga')
        ->and($orden->proximo_mantenimiento)->toBe('Cambio de válvula APS en 15 días');

    $html = view('pdf.informe-orden', app(InformeDeOrden::class)->datos($orden, conCostos: false))->render();

    expect($html)->toContain('Cambio de válvula APS en 15 días');
});
