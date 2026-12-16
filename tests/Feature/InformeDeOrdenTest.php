<?php

use App\Enums\EstadoOrdenTrabajo;
use App\Enums\TipoVehiculo;
use App\Models\OrdenTrabajo;
use App\Models\RepuestoOrden;
use App\Models\TareaOrden;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\InformeDeOrden;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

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
        ->post(route('mis-ordenes.terminar', $orden), ['fotos' => [UploadedFile::fake()->image('despues.jpg', 800, 600)], 'nota' => 'Quedó regulado.'])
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
        ->toContain('Zapata de freno')
        ->toContain('Quedó regulado.')
        ->toContain('Fotos · Antes')
        ->toContain('Fotos · Después')
        ->not->toContain('Costo de la orden');
});

it('keeps the report away from who cannot see maintenance', function (): void {
    $orden = ordenTrabajada($this->tracto, $this->mecanico);

    actingAs($this->mecanico)
        ->get(route('mantenimiento.ordenes.informe', $orden))
        ->assertForbidden();
});

it('shows in Lima time the start the mechanic marked and keeps the one typed by the workshop', function (): void {
    $orden = ordenTrabajada($this->tracto, $this->mecanico);
    $orden->update(['termino' => '2026-12-17 08:15:00', 'terminado_por' => null]);

    $datos = app(InformeDeOrden::class)->datos($orden->refresh(), conCostos: false);

    expect($datos['inicio']->format('d/m/Y H:i'))->toBe('16/12/2026 10:30')
        ->and($datos['termino']->format('d/m/Y H:i'))->toBe('17/12/2026 08:15');
});
