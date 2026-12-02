<?php

use App\Models\Vehiculo;
use App\Models\Viaje;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    Role::findOrCreate('admin', 'web');
});

/**
 * Una GR del tracto con la carreta indicada (o sin carreta) en ese día.
 */
function grDeEnganche(Vehiculo $tracto, ?Vehiculo $carreta, string $fecha, array $atributos = []): Viaje
{
    return Viaje::factory()->create([
        'fecha_emision' => $fecha,
        'fecha_traslado' => $fecha,
        'tracto_id' => $tracto->id,
        'placa_tracto' => $tracto->placa,
        'carreta_id' => $carreta?->id,
        'placa_carreta' => $carreta?->placa,
        ...$atributos,
    ]);
}

it('muestra en la ficha del tracto la carreta de su última GR', function (): void {
    $tracto = Vehiculo::factory()->create();
    $anterior = Vehiculo::factory()->carreta()->create();
    $actual = Vehiculo::factory()->carreta()->create();

    // La más reciente por fecha de traslado se carga primero: manda la fecha,
    // no el orden en que entraron las GR.
    $ultima = grDeEnganche($tracto, $actual, '2026-11-28');
    grDeEnganche($tracto, $anterior, '2026-11-20');

    actingAs(actorConRol('admin'))
        ->get(route('vehiculos.show', $tracto))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('vehiculos/show')
            ->where('enganche.vehiculo.id', $actual->id)
            ->where('enganche.placa', $actual->placa)
            ->where('enganche.gr.numero', $ultima->numero_gr)
            ->where('enganche.gr.fecha', '2026-11-28')
        );
});

it('deja al tracto sin carreta cuando no tiene ninguna GR', function (): void {
    $tracto = Vehiculo::factory()->create();

    actingAs(actorConRol('admin'))
        ->get(route('vehiculos.show', $tracto))
        ->assertInertia(fn (Assert $page) => $page->where('enganche', null));
});

it('deja al tracto sin carreta si su última GR salió sin carreta', function (): void {
    $tracto = Vehiculo::factory()->create();
    $carreta = Vehiculo::factory()->carreta()->create();

    grDeEnganche($tracto, $carreta, '2026-11-20');
    grDeEnganche($tracto, null, '2026-11-28');

    expect($tracto->engancheActual())
        ->vehiculo->toBeNull()
        ->placa->toBeNull();
});

it('no toma la carreta de una GR anulada', function (): void {
    $tracto = Vehiculo::factory()->create();
    $buena = Vehiculo::factory()->carreta()->create();
    $equivocada = Vehiculo::factory()->carreta()->create();

    grDeEnganche($tracto, $buena, '2026-11-20');
    grDeEnganche($tracto, $equivocada, '2026-11-28')->forceFill(['anulada_at' => now()])->save();

    expect($tracto->engancheActual()['vehiculo']['id'])->toBe($buena->id);
});

it('muestra la placa de la GR aunque la carreta no esté en el padrón', function (): void {
    $tracto = Vehiculo::factory()->create();

    grDeEnganche($tracto, null, '2026-11-28', ['placa_carreta' => 'XYZ-987']);

    expect($tracto->engancheActual())
        ->vehiculo->toBeNull()
        ->placa->toBe('XYZ-987');
});

it('no enlaza una carreta dada de baja, pero la nombra', function (): void {
    $tracto = Vehiculo::factory()->create();
    $carreta = Vehiculo::factory()->carreta()->create();

    grDeEnganche($tracto, $carreta, '2026-11-28');
    $carreta->delete();

    expect($tracto->engancheActual())
        ->vehiculo->toBeNull()
        ->placa->toBe($carreta->placa);
});

it('muestra en la ficha de la carreta el tracto que la jala', function (): void {
    $tracto = Vehiculo::factory()->create();
    $carreta = Vehiculo::factory()->carreta()->create();

    grDeEnganche($tracto, $carreta, '2026-11-28');

    actingAs(actorConRol('admin'))
        ->get(route('vehiculos.show', $carreta))
        ->assertInertia(fn (Assert $page) => $page
            ->where('enganche.vehiculo.id', $tracto->id)
            ->where('enganche.placa', $tracto->placa)
        );
});

it('deja a la carreta sin tracto cuando su tracto salió después con otra', function (): void {
    $tracto = Vehiculo::factory()->create();
    $carreta = Vehiculo::factory()->carreta()->create();
    $otra = Vehiculo::factory()->carreta()->create();

    grDeEnganche($tracto, $carreta, '2026-11-20');
    grDeEnganche($tracto, $otra, '2026-11-28');

    expect($carreta->engancheActual())->toBeNull()
        ->and($otra->engancheActual()['vehiculo']['id'])->toBe($tracto->id);
});

it('resuelve las parejas de toda la flota igual que la ficha de cada unidad', function (): void {
    $conCarreta = Vehiculo::factory()->create();
    $cambioDeCarreta = Vehiculo::factory()->create();
    $sinGr = Vehiculo::factory()->create();
    $salioSola = Vehiculo::factory()->create();
    $fueraDelPadron = Vehiculo::factory()->create();

    $fiel = Vehiculo::factory()->carreta()->create();
    $dejada = Vehiculo::factory()->carreta()->create();
    $nueva = Vehiculo::factory()->carreta()->create();
    $deBaja = Vehiculo::factory()->carreta()->create();

    grDeEnganche($conCarreta, $fiel, '2026-11-28');
    grDeEnganche($cambioDeCarreta, $dejada, '2026-11-20');
    grDeEnganche($cambioDeCarreta, $nueva, '2026-11-28');
    grDeEnganche($salioSola, $deBaja, '2026-11-20');
    grDeEnganche($salioSola, null, '2026-11-28');
    grDeEnganche($fueraDelPadron, null, '2026-11-28', ['placa_carreta' => 'XYZ-987']);
    // Anulada: no cuenta, la carreta fiel sigue con su tracto.
    grDeEnganche($sinGr, $fiel, '2026-11-30')->forceFill(['anulada_at' => now()])->save();
    $deBaja->delete();

    $parejas = Vehiculo::parejasActuales();

    foreach (Vehiculo::query()->get() as $unidad) {
        expect($parejas[$unidad->id] ?? null)->toBe($unidad->engancheActual()['placa'] ?? null);
    }

    expect($parejas)->toHaveCount(5)
        ->and($parejas[$conCarreta->id])->toBe($fiel->placa)
        ->and($parejas[$fiel->id])->toBe($conCarreta->placa)
        ->and($parejas[$cambioDeCarreta->id])->toBe($nueva->placa)
        ->and($parejas[$fueraDelPadron->id])->toBe('XYZ-987')
        ->and($parejas)->not->toHaveKeys([$sinGr->id, $salioSola->id, $dejada->id]);
});
