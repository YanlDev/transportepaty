<?php

use App\Models\Acople;
use App\Models\Conductor;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\Vuelta;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/**
 * Los avisos del equipamiento: nada frena al ticket ni al acople; solo se
 * entera quien levanta (operaciones, que hace de taller) de que hay una
 * entrega por hacer.
 */
beforeEach(function (): void {
    travelTo('2026-12-05 15:00:00');
    Queue::fake();
    Role::findOrCreate('operaciones', 'web');

    $this->operaciones = actorConRol('operaciones');
    $this->acople = Acople::factory()->create();
});

/**
 * Las alertas de equipamiento que le llegaron, de la más vieja a la más nueva.
 *
 * @return list<array<string, mixed>>
 */
function avisosDeEquipamiento(User $usuario): array
{
    return array_values($usuario->fresh()->notifications
        ->sortBy('created_at')
        ->pluck('data')
        ->filter(fn (array $aviso): bool => in_array($aviso['tipo'], ['ticket_con_otra_unidad', 'entrega_equipamiento_pendiente'], true))
        ->all());
}

/**
 * @param  array<string, mixed>  $cambios
 * @return array<string, mixed>
 */
function ticketDe(Acople $acople, array $cambios = []): array
{
    return [
        'tracto_id' => $acople->tracto_id,
        'carreta_id' => $acople->carreta_id,
        'conductor_id' => $acople->conductor_id,
        'inicio' => now()->toDateString(),
        'paradas' => [['sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado']],
        'rutas' => [['sentido' => 'ida', 'ruta_id' => rutaDelCatalogo('Concentrado a Pisco')->id, 'variante_ruta_id' => null]],
        ...$cambios,
    ];
}

it('says nothing while the ticket goes with the unit as it is coupled', function (): void {
    levantar($this->acople->tracto, ['Pala' => [1, 0]])->assertSessionHasNoErrors()->assertRedirect();

    actingAs(actorConRol('admin'))->post(route('vueltas.store'), ticketDe($this->acople))->assertSessionHasNoErrors();

    expect(avisosDeEquipamiento($this->operaciones))->toBe([]);
});

it('tells who lifts when a ticket goes out with another driver or another trailer', function (): void {
    levantar($this->acople->tracto, ['Pala' => [1, 0]])->assertSessionHasNoErrors()->assertRedirect();
    $otro = Conductor::factory()->create();

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.store'), ticketDe($this->acople, ['conductor_id' => $otro->id]))
        ->assertSessionHasNoErrors();

    $vuelta = Vuelta::query()->sole();
    $aviso = collect(avisosDeEquipamiento($this->operaciones))->sole();

    expect($aviso['tipo'])->toBe('ticket_con_otra_unidad')
        ->and($aviso['titulo'])->toBe("Ticket {$vuelta->codigo}: {$this->acople->tracto->placa} sale con otro conductor")
        ->and($aviso['mensaje'])->toContain($this->acople->conductor->nombre_completo)
        ->and($aviso['mensaje'])->toContain("El ticket va con {$otro->nombre_completo}.")
        ->and($aviso['url'])->toBe(route('mantenimiento.equipamiento.show', $this->acople->tracto_id));

    // Corregir otra cosa del ticket no repite el aviso…
    actingAs(actorConRol('admin'))
        ->put(route('vueltas.update', $vuelta), ticketDe($this->acople, ['conductor_id' => $otro->id, 'inicio' => now()->addDay()->toDateString()]))
        ->assertSessionHasNoErrors();

    expect(avisosDeEquipamiento($this->operaciones))->toHaveCount(1);

    // …pero cambiarle la carreta sí avisa, y solo de la carreta.
    $carreta = Vehiculo::factory()->carreta()->create();

    actingAs(actorConRol('admin'))
        ->put(route('vueltas.update', $vuelta), ticketDe($this->acople, ['conductor_id' => $otro->id, 'carreta_id' => $carreta->id]))
        ->assertSessionHasNoErrors();

    $segundo = collect(avisosDeEquipamiento($this->operaciones))->last();

    expect(avisosDeEquipamiento($this->operaciones))->toHaveCount(2)
        ->and($segundo['titulo'])->toEndWith('sale con otra carreta')
        ->and($segundo['mensaje'])->toContain("El ticket va con la carreta {$carreta->placa}.");
});

it('does not ask for a handover of a unit that was never lifted or never coupled', function (): void {
    $otro = Conductor::factory()->create();

    // Acoplada pero sin levantamiento: todavía no se le entregó nada a nadie.
    actingAs(actorConRol('admin'))
        ->post(route('vueltas.store'), ticketDe($this->acople, ['conductor_id' => $otro->id]))
        ->assertSessionHasNoErrors();

    // Sin acoplar: no hay con qué comparar.
    actingAs(actorConRol('admin'))->post(route('vueltas.store'), [
        ...ticketDe($this->acople, ['conductor_id' => Conductor::factory()->create()->id, 'carreta_id' => null]),
        'tracto_id' => Vehiculo::factory()->create()->id,
    ])->assertSessionHasNoErrors();

    expect(avisosDeEquipamiento($this->operaciones))->toBe([]);
});

it('tells who lifts that a handover is pending when a lifted unit changes driver', function (): void {
    levantar($this->acople->tracto, ['Pala' => [1, 0]])->assertSessionHasNoErrors()->assertRedirect();
    $nuevo = Conductor::factory()->create();
    $quienAcopla = deTaller();

    $acoplar = fn (array $datos) => actingAs($quienAcopla)->post(route('mantenimiento.equipamiento.acople.store', $this->acople->tracto), [
        'carreta_id' => $this->acople->carreta_id,
        'conductor_id' => $nuevo->id,
        'desde' => '2026-12-03',
        ...$datos,
    ]);

    $acoplar([])->assertSessionHasNoErrors()->assertRedirect();

    $aviso = collect(avisosDeEquipamiento($this->operaciones))->sole();

    expect($aviso['tipo'])->toBe('entrega_equipamiento_pendiente')
        ->and($aviso['titulo'])->toBe("{$this->acople->tracto->placa}: falta entregar el equipamiento a {$nuevo->nombre_completo}")
        ->and($aviso['mensaje'])->toContain('El último levantamiento es del 01/12')
        ->and($aviso['mensaje'])->toContain($this->acople->conductor->nombre_completo)
        ->and($aviso['url'])->toBe(route('mantenimiento.equipamiento.levantamiento', $this->acople->tracto));

    // Cambiarle además la carreta es otra cosa por hacer: avisa de nuevo.
    $acoplar(['carreta_id' => Vehiculo::factory()->carreta()->create()->id, 'desde' => '2026-12-04'])
        ->assertSessionHasNoErrors()->assertRedirect();

    expect(collect(avisosDeEquipamiento($this->operaciones))->last()['titulo'])->toContain('cambió de conductor y de carreta');

    // Hecha la entrega no queda nada que avisar.
    levantar($this->acople->tracto, ['Pala' => [1, 0]], '2026-12-05')->assertSessionHasNoErrors()->assertRedirect();

    expect(avisosDeEquipamiento($this->operaciones))->toHaveCount(2);
});

it('does not announce a handover for a unit that was never lifted', function (): void {
    actingAs(deTaller())->post(route('mantenimiento.equipamiento.acople.store', $this->acople->tracto), [
        'carreta_id' => $this->acople->carreta_id,
        'conductor_id' => Conductor::factory()->create()->id,
        'desde' => '2026-12-03',
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect(avisosDeEquipamiento($this->operaciones))->toBe([]);
});
