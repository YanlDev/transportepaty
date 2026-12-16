<?php

use App\Enums\EstadoOrdenTrabajo;
use App\Enums\TipoVehiculo;
use App\Models\Acople;
use App\Models\Conductor;
use App\Models\OrdenTrabajo;
use App\Models\RepuestoOrden;
use App\Models\TareaOrden;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\InformeDeOrden;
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
