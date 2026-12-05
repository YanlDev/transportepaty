<?php

use App\Models\Acople;
use App\Models\Conductor;
use App\Models\ConteoEquipamiento;
use App\Models\DetalleConteoEquipamiento;
use App\Models\User;
use App\Services\AcoplesDeUnidades;
use App\Services\ActasDeEquipamiento;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

beforeEach(function (): void {
    travelTo('2026-12-05 15:00:00');
});

/**
 * Una unidad levantada con un conductor y entregada después a otro, con un
 * extintor que ya no apareció.
 *
 * @return array{acople: Acople, saliente: Conductor, entrante: Conductor, entrega: ConteoEquipamiento}
 */
function unidadEntregada(): array
{
    $acople = Acople::factory()->create();
    $saliente = $acople->conductor;
    $entrante = Conductor::factory()->create();

    levantar($acople->tracto, ['Extintor' => [2, 1], 'Pala' => [1, 0]], '2026-12-01')->assertSessionHasNoErrors()->assertRedirect();

    app(AcoplesDeUnidades::class)->cambiar($acople->tracto, $acople->carreta_id, $entrante->id, CarbonImmutable::parse('2026-12-03'));

    levantar($acople->tracto, ['Extintor' => [1, 1], 'Pala' => [1, 0]], '2026-12-04')->assertSessionHasNoErrors()->assertRedirect();

    return [
        'acople' => $acople,
        'saliente' => $saliente,
        'entrante' => $entrante,
        'entrega' => ConteoEquipamiento::query()->latest('id')->firstOrFail(),
    ];
}

it('writes down what did not show up at the handover, against whoever had the unit', function (): void {
    ['acople' => $acople, 'saliente' => $saliente, 'entrante' => $entrante, 'entrega' => $entrega] = unidadEntregada();

    $primero = ConteoEquipamiento::query()->oldest('id')->firstOrFail();

    // El primero no tenía a nadie antes, ni nada que echar en falta.
    expect($primero->conductor_anterior_id)->toBeNull()
        ->and((int) $primero->detalles()->sum('faltaron'))->toBe(0)
        ->and($entrega->conductor_id)->toBe($entrante->id)
        ->and($entrega->conductor_anterior_id)->toBe($saliente->id)
        // Faltó un extintor, y se anota una sola vez aunque el ítem vaya en dos fierros.
        ->and(DetalleConteoEquipamiento::query()->where('faltaron', '>', 0)->sole()->item_equipamiento_id)->toBe(item('Extintor')->id)
        ->and((int) $entrega->detalles()->sum('faltaron'))->toBe(1);

    $actas = app(ActasDeEquipamiento::class);

    expect($actas->tituloDe($primero))->toBe('Acta de levantamiento de equipamiento')
        ->and($actas->tituloDe($entrega))->toBe('Acta de entrega de equipamiento')
        ->and($actas->faltantes(conductorId: $saliente->id))->toBe([[
            'fecha' => '2026-12-04',
            'unidad' => $acople->tracto->placa,
            'item' => 'Extintor',
            'cantidad' => 1,
            'a_cargo_de' => $saliente->nombre_completo,
            'recibio' => $entrante->nombre_completo,
        ]])
        // Al que recibe no se le carga lo que no encontró.
        ->and($actas->faltantes(conductorId: $entrante->id))->toBe([]);

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.show', $acople->tracto))
        ->assertInertia(fn ($page) => $page
            ->where('conteos.0.conductor', $entrante->nombre_completo)
            ->where('conteos.0.entrego', $saliente->nombre_completo)
            ->where('conteos.0.faltaron', [['item' => 'Extintor', 'cantidad' => 1]])
            ->where('conteos.0.acta_firmada', null)
            ->where('conteos.1.entrego', null)
            ->where('conteos.1.faltaron', [])
        );
});

it('does not count as missing what was only a same-driver review', function (): void {
    $acople = Acople::factory()->create();

    levantar($acople->tracto, ['Pala' => [1, 0]], '2026-12-01')->assertSessionHasNoErrors()->assertRedirect();
    levantar($acople->tracto, ['Pala' => [1, 0]], '2026-12-04')->assertSessionHasNoErrors()->assertRedirect();

    $repaso = ConteoEquipamiento::query()->latest('id')->firstOrFail();

    expect($repaso->conductor_anterior_id)->toBe($acople->conductor_id)
        ->and(app(ActasDeEquipamiento::class)->tituloDe($repaso))->toBe('Acta de revisión de equipamiento')
        ->and(app(ActasDeEquipamiento::class)->faltantes(vehiculo: $acople->tracto))->toBe([]);
});

it('prints the act of a count, alone or with its photos', function (): void {
    Storage::fake('public');
    $acople = Acople::factory()->create();

    levantar($acople->tracto, [
        'Extintor' => [2, 1],
        'Pala' => [1, 0, ['fotos' => [UploadedFile::fake()->image('pala.jpg', 400, 300)]]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $conteo = ConteoEquipamiento::query()->sole();
    $placa = str_replace('-', '', $acople->tracto->placa);

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.conteos.acta', $conteo))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertDownload("acta-equipamiento-{$placa}-2026-12-01.pdf");

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.conteos.acta', [$conteo, 'fotos' => 1]))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    // El acta dice qué recibió quién, dónde va cada cosa y con qué código.
    $html = view('pdf.acta-equipamiento', app(ActasDeEquipamiento::class)->datosDelActa($conteo, true))->render();

    expect($html)->toContain('Acta de levantamiento de equipamiento')
        ->toContain(e($acople->conductor->nombre_completo))
        ->toContain(str_replace('-', '', $acople->carreta->placa))
        ->toContain('Extintor')
        // Con fotos, cada una va en el anexo.
        ->toContain('<img class="foto"');
});

it('prints the act of a handover with what did not show up', function (): void {
    ['saliente' => $saliente, 'entrante' => $entrante, 'entrega' => $entrega] = unidadEntregada();

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.conteos.acta', $entrega))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $html = view('pdf.acta-equipamiento', app(ActasDeEquipamiento::class)->datosDelActa($entrega))->render();

    expect($html)->toContain('Acta de entrega de equipamiento')
        ->toContain('No apareció en esta entrega')
        ->toContain('1 de Extintor')
        ->toContain('Estaba a cargo de '.e($saliente->nombre_completo))
        ->toContain(e($entrante->nombre_completo));
});

it('keeps the signed act of a count, and a new one replaces it', function (): void {
    Storage::fake('public');
    $acople = Acople::factory()->create();
    levantar($acople->tracto, ['Pala' => [1, 0]])->assertSessionHasNoErrors()->assertRedirect();
    $conteo = ConteoEquipamiento::query()->sole();

    $subir = fn (?UploadedFile $archivo) => actingAs(deTaller())
        ->post(route('mantenimiento.equipamiento.conteos.firmada', $conteo), ['archivo' => $archivo]);

    $subir(null)->assertSessionHasErrors('archivo');
    $subir(UploadedFile::fake()->image('acta.jpg', 600, 800))->assertSessionHasNoErrors()->assertRedirect();
    $subir(UploadedFile::fake()->image('acta-bien.jpg', 600, 800))->assertSessionHasNoErrors()->assertRedirect();

    expect($conteo->fresh()->getMedia(ConteoEquipamiento::ACTA_FIRMADA))->toHaveCount(1);

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.show', $acople->tracto))
        ->assertInertia(fn ($page) => $page->where('conteos.0.acta_firmada', fn (?string $url): bool => $url !== null));
});

it('prints the report of a unit: what it has, who drove it and its counts', function (): void {
    ['acople' => $acople, 'saliente' => $saliente, 'entrante' => $entrante] = unidadEntregada();
    $placa = str_replace('-', '', $acople->tracto->placa);

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.reporte', $acople->tracto))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertDownload("equipamiento-{$placa}-2026-12-05.pdf");

    // El de la carreta sale igual, con el tracto que la jala.
    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.reporte', $acople->carreta))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $html = view('pdf.reporte-unidad', app(ActasDeEquipamiento::class)->datosDelReporte($acople->tracto))->render();

    expect($html)->toContain($placa.' + '.str_replace('-', '', $acople->carreta->placa))
        ->toContain(e($saliente->nombre_completo))
        ->toContain(e($entrante->nombre_completo))
        ->toContain('Lo que no apareció en las entregas');
});

it('only lets in who can see the equipment, and only who lifts can upload', function (): void {
    $acople = Acople::factory()->create();
    levantar($acople->tracto, ['Pala' => [1, 0]])->assertSessionHasNoErrors()->assertRedirect();
    $conteo = ConteoEquipamiento::query()->sole();
    $ajeno = User::factory()->create();

    actingAs($ajeno)->get(route('mantenimiento.equipamiento.conteos.acta', $conteo))->assertForbidden();
    actingAs($ajeno)->get(route('mantenimiento.equipamiento.reporte', $acople->tracto))->assertForbidden();
    actingAs($ajeno)
        ->post(route('mantenimiento.equipamiento.conteos.firmada', $conteo), ['archivo' => UploadedFile::fake()->image('acta.jpg')])
        ->assertForbidden();
});

it('shows on the driver file the unit they hold and what did not show up when they handed one over', function (): void {
    ['acople' => $acople, 'saliente' => $saliente, 'entrante' => $entrante, 'entrega' => $entrega] = unidadEntregada();

    $ficha = fn (Conductor $conductor) => actingAs(actorConRol('admin'))->get(route('conductores.show', $conductor));

    $ficha($entrante)->assertInertia(fn ($page) => $page
        ->where('equipamiento.unidad.tracto_id', $acople->tracto_id)
        ->where('equipamiento.unidad.carreta', $acople->carreta->placa)
        ->where('equipamiento.unidad.desde', '2026-12-03')
        ->where('equipamiento.ultima_entrega.conteo_id', $entrega->id)
        ->where('equipamiento.faltantes', [])
    );

    // El que entregó ya no tiene la unidad, y lo que faltó queda a su nombre.
    $ficha($saliente)->assertInertia(fn ($page) => $page
        ->where('equipamiento.unidad', null)
        ->where('equipamiento.ultima_entrega.fecha', '2026-12-01')
        ->has('equipamiento.faltantes', 1)
        ->where('equipamiento.faltantes.0.item', 'Extintor')
        ->where('equipamiento.faltantes.0.cantidad', 1)
    );

    // Quien no ve el equipamiento no recibe nada de esto.
    $rol = Role::findOrCreate('solo_conductores', 'web');
    $rol->syncPermissions(['conductores.ver']);

    actingAs(User::factory()->create()->assignRole($rol))
        ->get(route('conductores.show', $saliente))
        ->assertInertia(fn ($page) => $page->where('equipamiento', null));
});
