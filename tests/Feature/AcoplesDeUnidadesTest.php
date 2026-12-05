<?php

use App\Enums\Permiso;
use App\Models\Acople;
use App\Models\Conductor;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\Vuelta;
use App\Services\AcoplesDeUnidades;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\travelTo;

beforeEach(function (): void {
    travelTo('2026-12-05 15:00:00');
});

/** Quien levanta el equipamiento: es quien acopla. */
function quienAcopla(): User
{
    $rol = Role::findOrCreate('base', 'web');
    $rol->syncPermissions([Permiso::MantenimientoVer->value, Permiso::MantenimientoEquipamiento->value]);

    return User::factory()->create()->assignRole($rol);
}

/**
 * @param  array<string, mixed>  $datos
 */
function acoplar(Vehiculo $tracto, array $datos): TestResponse
{
    return actingAs(quienAcopla())->post(route('mantenimiento.equipamiento.acople.store', $tracto), $datos);
}

it('couples a tractor with its trailer and its driver', function (): void {
    $tracto = Vehiculo::factory()->create();
    $carreta = Vehiculo::factory()->carreta()->create();
    $conductor = Conductor::factory()->create();

    acoplar($tracto, ['carreta_id' => $carreta->id, 'conductor_id' => $conductor->id, 'desde' => '2026-12-01'])
        ->assertSessionHasNoErrors();

    $acople = Acople::query()->sole();

    expect($acople->tracto_id)->toBe($tracto->id)
        ->and($acople->carreta_id)->toBe($carreta->id)
        ->and($acople->conductor_id)->toBe($conductor->id)
        ->and($acople->desde->toDateString())->toBe('2026-12-01')
        ->and($acople->hasta)->toBeNull();
});

it('keeps who drove before when the driver changes', function (): void {
    $anterior = Acople::factory()->create(['desde' => '2026-11-01']);
    $nuevo = Conductor::factory()->create();

    acoplar($anterior->tracto, [
        'carreta_id' => $anterior->carreta_id,
        'conductor_id' => $nuevo->id,
        'desde' => '2026-12-03',
        'nota' => 'Descanso',
    ])->assertSessionHasNoErrors();

    $vigente = Acople::query()->vigentes()->sole();

    expect($anterior->refresh()->hasta?->toDateString())->toBe('2026-12-03')
        ->and($vigente->conductor_id)->toBe($nuevo->id)
        ->and($vigente->carreta_id)->toBe($anterior->carreta_id)
        ->and($vigente->desde->toDateString())->toBe('2026-12-03')
        ->and($vigente->nota)->toBe('Descanso');
});

it('takes the trailer out of the unit it was in', function (): void {
    $otra = Acople::factory()->create(['desde' => '2026-11-01']);
    $tracto = Vehiculo::factory()->create(['placa' => 'TCD-908']);

    acoplar($tracto, ['carreta_id' => $otra->carreta_id, 'desde' => '2026-12-04'])
        ->assertSessionHasNoErrors();

    $deLaOtra = Acople::query()->vigentes()->where('tracto_id', $otra->tracto_id)->sole();

    expect($otra->refresh()->hasta?->toDateString())->toBe('2026-12-04')
        // La otra unidad sigue con su conductor, ya sin la carreta.
        ->and($deLaOtra->carreta_id)->toBeNull()
        ->and($deLaOtra->conductor_id)->toBe($otra->conductor_id)
        ->and($deLaOtra->nota)->toContain('pasó a TCD-908')
        ->and(Acople::query()->vigentes()->where('tracto_id', $tracto->id)->sole()->carreta_id)->toBe($otra->carreta_id);
});

it('corrects in place what was coupled that same day', function (): void {
    $tracto = Vehiculo::factory()->create();
    $equivocado = Conductor::factory()->create();
    $correcto = Conductor::factory()->create();

    acoplar($tracto, ['conductor_id' => $equivocado->id, 'desde' => '2026-12-05'])->assertSessionHasNoErrors();
    acoplar($tracto, ['conductor_id' => $correcto->id, 'desde' => '2026-12-05'])->assertSessionHasNoErrors();

    expect(Acople::query()->sole()->conductor_id)->toBe($correcto->id);
});

it('leaves the tractor alone when it loses both', function (): void {
    $acople = Acople::factory()->create(['desde' => '2026-11-01']);

    acoplar($acople->tracto, ['carreta_id' => null, 'conductor_id' => null, 'desde' => '2026-12-02'])
        ->assertSessionHasNoErrors();

    expect(Acople::query()->vigentes()->count())->toBe(0)
        ->and($acople->refresh()->hasta?->toDateString())->toBe('2026-12-02');
});

it('rejects a change that changes nothing, starts too early or is in the future', function (): void {
    $acople = Acople::factory()->create(['desde' => '2026-11-10']);
    $igual = ['carreta_id' => $acople->carreta_id, 'conductor_id' => $acople->conductor_id];

    acoplar($acople->tracto, [...$igual, 'desde' => '2026-12-01'])->assertSessionHasErrors('carreta_id');
    acoplar($acople->tracto, ['carreta_id' => $acople->carreta_id, 'desde' => '2026-11-05'])->assertSessionHasErrors('desde');
    acoplar($acople->tracto, ['carreta_id' => $acople->carreta_id, 'desde' => '2026-12-20'])->assertSessionHasErrors('desde');
    acoplar(Vehiculo::factory()->create(), ['desde' => '2026-12-01'])->assertSessionHasErrors('carreta_id');

    expect(Acople::query()->count())->toBe(1);
});

it('only couples tractors, with active drivers and real trailers', function (): void {
    $tracto = Vehiculo::factory()->create();

    acoplar(Vehiculo::factory()->carreta()->create(), ['conductor_id' => Conductor::factory()->create()->id, 'desde' => '2026-12-01'])
        ->assertNotFound();
    acoplar($tracto, ['conductor_id' => Conductor::factory()->inactivo()->create()->id, 'desde' => '2026-12-01'])
        ->assertSessionHasErrors('conductor_id');
    acoplar($tracto, ['carreta_id' => Vehiculo::factory()->create()->id, 'desde' => '2026-12-01'])
        ->assertSessionHasErrors('carreta_id');
});

it('does not let someone without the permission couple', function (): void {
    $rol = Role::findOrCreate('mira', 'web');
    $rol->syncPermissions([Permiso::MantenimientoVer->value]);

    actingAs(User::factory()->create()->assignRole($rol))
        ->post(route('mantenimiento.equipamiento.acople.store', Vehiculo::factory()->create()), [
            'conductor_id' => Conductor::factory()->create()->id,
            'desde' => '2026-12-01',
        ])
        ->assertForbidden();
});

it('proposes what the last ticket says, unless it is already in another unit', function (): void {
    $tracto = Vehiculo::factory()->create();
    $carreta = Vehiculo::factory()->carreta()->create();
    $conductor = Conductor::factory()->create();
    Vuelta::factory()->create(['tracto_id' => $tracto->id, 'carreta_id' => $carreta->id, 'conductor_id' => $conductor->id]);

    $acoples = app(AcoplesDeUnidades::class);

    expect($acoples->propuesta($tracto))->toBe(['carreta_id' => $carreta->id, 'conductor_id' => $conductor->id]);

    Acople::factory()->create(['carreta_id' => $carreta->id]);

    expect($acoples->propuesta($tracto))->toBe(['carreta_id' => null, 'conductor_id' => $conductor->id]);
});

it('lists the fleet by unit, with the loose trailers apart', function (): void {
    $acople = Acople::factory()->create();
    $sinAcoplar = Vehiculo::factory()->create();
    $suelta = Vehiculo::factory()->carreta()->create();

    actingAs(quienAcopla())
        ->get(route('mantenimiento.equipamiento.index'))
        ->assertInertia(fn ($page) => $page
            ->component('mantenimiento/equipamiento/index')
            ->has('unidades', 2)
            ->where('unidades', fn ($unidades): bool => collect($unidades)->contains(
                fn (array $unidad): bool => $unidad['id'] === $acople->tracto_id
                    && $unidad['carreta']['id'] === $acople->carreta_id
                    && $unidad['conductor'] === $acople->conductor->nombre_completo
                    && $unidad['acoplada_desde'] === '2026-11-01'
                    // Lo del tracto y lo de la carreta, juntos.
                    && collect($unidad['items'])->pluck('nombre')->intersect(['Extintor', 'Faja de 4" con chicharra'])->count() === 2
            ) && collect($unidades)->contains(
                fn (array $unidad): bool => $unidad['id'] === $sinAcoplar->id && $unidad['carreta'] === null && $unidad['acoplada_desde'] === null
            ))
            ->has('sueltas', 1)
            ->where('sueltas.0.id', $suelta->id)
        );
});

it('shows on the card who the unit is with and who it was with', function (): void {
    $anterior = Acople::factory()->cerrado('2026-11-20')->create(['desde' => '2026-11-01']);
    $vigente = Acople::factory()->create(['tracto_id' => $anterior->tracto_id, 'desde' => '2026-11-20']);

    actingAs(quienAcopla())
        ->get(route('mantenimiento.equipamiento.show', $anterior->tracto))
        ->assertInertia(fn ($page) => $page
            ->where('acople.id', $vigente->id)
            ->where('acople.carreta.id', $vigente->carreta_id)
            ->has('historialAcoples', 2)
            ->where('historialAcoples.1.hasta', '2026-11-20')
            ->has('acoplar.carretas', 2)
            ->where('acoplar.propuesta', null)
        );

    // Desde la carreta se ve quién la jala, pero no se acopla.
    actingAs(quienAcopla())
        ->get(route('mantenimiento.equipamiento.show', $vigente->carreta))
        ->assertInertia(fn ($page) => $page
            ->where('acople.tracto.id', $vigente->tracto_id)
            ->where('acoplar', null)
        );
});

it('couples the fleet from the last ticket of each tractor, the latest ticket winning', function (): void {
    travelTo('2026-12-05 15:00:00');

    $carreta = Vehiculo::factory()->carreta()->create();
    $conductor = Conductor::factory()->create();
    $reciente = Vehiculo::factory()->create(['placa' => 'AAA-111']);
    $anterior = Vehiculo::factory()->create(['placa' => 'BBB-222']);
    $parado = Vehiculo::factory()->create(['placa' => 'CCC-333']);
    $yaAcoplado = Acople::factory()->create();

    // Los dos usaron la misma carreta; se la queda el que salió último.
    Vuelta::factory()->create(['tracto_id' => $anterior->id, 'carreta_id' => $carreta->id, 'conductor_id' => $conductor->id, 'inicio' => '2026-11-20']);
    Vuelta::factory()->create(['tracto_id' => $reciente->id, 'carreta_id' => $carreta->id, 'conductor_id' => Conductor::factory()->create()->id, 'inicio' => '2026-12-02']);
    // Un tracto que no sale hace meses no se acopla.
    Vuelta::factory()->create(['tracto_id' => $parado->id, 'carreta_id' => Vehiculo::factory()->carreta()->create()->id, 'inicio' => '2026-08-01']);
    // Y al que ya se acopló a mano no se le pisa con su ticket.
    Vuelta::factory()->create(['tracto_id' => $yaAcoplado->tracto_id, 'carreta_id' => Vehiculo::factory()->carreta()->create()->id, 'inicio' => '2026-12-03']);

    // Sin --aplicar no guarda nada.
    artisan('equipamiento:acoplar-desde-tickets')->assertSuccessful();

    expect(Acople::query()->count())->toBe(1);

    artisan('equipamiento:acoplar-desde-tickets', ['--aplicar' => true])->assertSuccessful();

    $delReciente = Acople::query()->vigentes()->where('tracto_id', $reciente->id)->sole();
    $delAnterior = Acople::query()->vigentes()->where('tracto_id', $anterior->id)->sole();

    expect($delReciente->carreta_id)->toBe($carreta->id)
        ->and($delReciente->desde->toDateString())->toBe('2026-12-02')
        ->and($delAnterior->carreta_id)->toBeNull()
        ->and($delAnterior->conductor_id)->toBe($conductor->id)
        ->and(Acople::query()->where('tracto_id', $parado->id)->exists())->toBeFalse()
        ->and($yaAcoplado->fresh()->hasta)->toBeNull()
        ->and(Acople::query()->count())->toBe(3);

    // Correrlo de nuevo no cambia nada.
    artisan('equipamiento:acoplar-desde-tickets', ['--aplicar' => true])->assertSuccessful();

    expect(Acople::query()->count())->toBe(3);
});
