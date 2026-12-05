<?php

use App\Enums\EstadoEquipamiento;
use App\Enums\Permiso;
use App\Enums\TipoMovimientoEquipamiento;
use App\Models\Acople;
use App\Models\Conductor;
use App\Models\ConteoEquipamiento;
use App\Models\DetalleConteoEquipamiento;
use App\Models\ItemEquipamiento;
use App\Models\MovimientoEquipamiento;
use App\Models\PiezaEquipamiento;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\AcoplesDeUnidades;
use App\Services\EquipamientoDeUnidades;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

beforeEach(function (): void {
    travelTo('2026-12-05 15:00:00');
});

/** Quien levanta en base. */
function deTaller(): User
{
    $rol = Role::findOrCreate('base', 'web');
    $rol->syncPermissions([Permiso::MantenimientoVer->value, Permiso::MantenimientoEquipamiento->value]);

    return User::factory()->create()->assignRole($rol);
}

function item(string $nombre): ItemEquipamiento
{
    return ItemEquipamiento::query()->where('nombre', $nombre)->sole();
}

/**
 * @param  array<string, array{0: int, 1: int, 2?: array<string, mixed>}>  $cosas  por nombre: cuántas hay, cuántas de esas en la carreta, y lo demás
 */
function levantar(Vehiculo $unidad, array $cosas, string $fecha = '2026-12-01'): TestResponse
{
    return actingAs(deTaller())->post(route('mantenimiento.equipamiento.store', $unidad), [
        'fecha' => $fecha,
        'items' => collect($cosas)
            ->map(fn (array $cosa, string $nombre): array => ['id' => item($nombre)->id, 'buenas' => $cosa[0], 'danadas' => 0, 'en_carreta' => $cosa[1], ...($cosa[2] ?? [])])
            ->values()
            ->all(),
    ]);
}

/**
 * @return array<string, mixed>
 */
function filaDe(Vehiculo $unidad, string $nombre): array
{
    return collect(app(EquipamientoDeUnidades::class)->paraVehiculo($unidad)['items'])->firstWhere('nombre', $nombre);
}

it('lifts the tractor and its trailer in one go, in the name of the driver who receives it', function (): void {
    $acople = Acople::factory()->create();
    $tracto = $acople->tracto;

    levantar($tracto, ['Extintor' => [2, 1], 'Faja de 4" con chicharra' => [8, 8], 'Pala' => [1, 0]])
        ->assertSessionHasNoErrors()->assertRedirect();

    $conteo = ConteoEquipamiento::query()->sole();

    expect($conteo->vehiculo_id)->toBe($tracto->id)
        ->and($conteo->carreta_id)->toBe($acople->carreta_id)
        ->and($conteo->conductor_id)->toBe($acople->conductor_id)
        ->and($conteo->acople_id)->toBe($acople->id);

    // Cada cosa queda en la cuenta del fierro en el que está.
    $inicial = fn (int $vehiculoId, string $nombre): int => (int) MovimientoEquipamiento::query()
        ->where('tipo', TipoMovimientoEquipamiento::SaldoInicial)
        ->where('vehiculo_id', $vehiculoId)
        ->where('item_equipamiento_id', item($nombre)->id)
        ->sum('cantidad');

    expect($inicial($tracto->id, 'Extintor'))->toBe(1)
        ->and($inicial($acople->carreta_id, 'Extintor'))->toBe(1)
        ->and($inicial($acople->carreta_id, 'Faja de 4" con chicharra'))->toBe(8)
        ->and($inicial($tracto->id, 'Faja de 4" con chicharra'))->toBe(0)
        // Y cada extintor recibe su código en el suyo.
        ->and(PiezaEquipamiento::query()->where('item_equipamiento_id', item('Extintor')->id)->pluck('vehiculo_id')->sort()->values()->all())
        ->toBe(collect([$tracto->id, $acople->carreta_id])->sort()->values()->all());

    $extintor = filaDe($tracto, 'Extintor');

    expect($extintor['asignado'])->toBe(2)
        ->and($extintor['en_tracto'])->toBe(1)
        ->and($extintor['en_carreta'])->toBe(1)
        ->and(filaDe($tracto, 'Faja de 4" con chicharra')['en_carreta'])->toBe(8);
});

it('asks the whole unit for what it must carry, wherever each thing is', function (): void {
    item('Extintor')->update(['minimo' => 2]);
    $acople = Acople::factory()->create();

    levantar($acople->tracto, ['Extintor' => [2, 1]])->assertSessionHasNoErrors()->assertRedirect();

    expect(filaDe($acople->tracto, 'Extintor')['faltan'])->toBe(0);

    // Sin la carreta, el tracto se queda con uno solo.
    app(AcoplesDeUnidades::class)->cambiar($acople->tracto, null, $acople->conductor_id, CarbonImmutable::parse('2026-12-03'));

    expect(filaDe($acople->tracto, 'Extintor')['faltan'])->toBe(1)
        ->and(filaDe($acople->tracto, 'Extintor')['asignado'])->toBe(1)
        // La carreta suelta conserva el suyo, y a ella no se le exige.
        ->and(filaDe($acople->carreta, 'Extintor')['asignado'])->toBe(1)
        ->and(filaDe($acople->carreta, 'Extintor')['faltan'])->toBe(0);
});

it('lets the trailer take its things to the unit it goes to', function (): void {
    $acople = Acople::factory()->create();
    levantar($acople->tracto, ['Faja de 4" con chicharra' => [8, 8]])->assertSessionHasNoErrors()->assertRedirect();

    $otro = Vehiculo::factory()->create();
    app(AcoplesDeUnidades::class)->cambiar($otro, $acople->carreta_id, null, CarbonImmutable::parse('2026-12-04'));

    $delOtro = app(EquipamientoDeUnidades::class)->paraVehiculo($otro);

    expect(filaDe($otro, 'Faja de 4" con chicharra')['asignado'])->toBe(8)
        ->and($delOtro['estado'])->not->toBe(EstadoEquipamiento::SinContar)
        // El tracto que la dejó ya no las tiene.
        ->and(filaDe($acople->tracto, 'Faja de 4" con chicharra')['asignado'])->toBe(0)
        // Acoplada, lo suyo ya no se cuenta aparte.
        ->and(app(EquipamientoDeUnidades::class)->paraVehiculo($acople->carreta)['acoplada'])->toBeTrue();
});

it('moves by itself what changed place inside the unit', function (): void {
    $acople = Acople::factory()->create();
    $tracto = $acople->tracto;

    levantar($tracto, ['Extintor' => [2, 0]])->assertSessionHasNoErrors()->assertRedirect();
    levantar($tracto, ['Extintor' => [2, 1]], '2026-12-04')->assertSessionHasNoErrors()->assertRedirect();

    $traslado = MovimientoEquipamiento::query()->where('tipo', TipoMovimientoEquipamiento::Traslado)->sole();
    $extintor = filaDe($tracto, 'Extintor');

    expect($traslado->vehiculo_id)->toBe($tracto->id)
        ->and($traslado->vehiculo_destino_id)->toBe($acople->carreta_id)
        ->and($traslado->cantidad)->toBe(1)
        ->and($traslado->pieza_equipamiento_id)->not->toBeNull()
        ->and($extintor['asignado'])->toBe(2)
        ->and($extintor['en_carreta'])->toBe(1)
        ->and($extintor['sin_explicar'])->toBe(0)
        ->and(collect($extintor['piezas'])->where('en_carreta', true))->toHaveCount(1)
        // Sigue sin poder aparecer más de lo que la unidad tiene.
        ->and(PiezaEquipamiento::query()->count())->toBe(2);

    levantar($tracto, ['Extintor' => [3, 1]], '2026-12-05')->assertSessionHasErrors('items.0.buenas');
    levantar($tracto, ['Extintor' => [1, 2]], '2026-12-05')->assertSessionHasErrors('items.0.en_carreta');
});

it('keeps the previous photos when the thing is the same', function (): void {
    Storage::fake('public');
    $acople = Acople::factory()->create();

    levantar($acople->tracto, ['Pala' => [1, 0, ['fotos' => [UploadedFile::fake()->image('pala.jpg', 400, 300)]]]], '2026-12-01')
        ->assertSessionHasNoErrors()->assertRedirect();
    levantar($acople->tracto, ['Pala' => [1, 0]], '2026-12-04')->assertSessionHasNoErrors()->assertRedirect();

    $primero = DetalleConteoEquipamiento::query()->whereHas('media')->sole();
    $segundo = DetalleConteoEquipamiento::query()->whereNotNull('fotos_de_id')->sole();

    expect($segundo->fotos_de_id)->toBe($primero->id)
        ->and($segundo->getMedia('fotos'))->toHaveCount(0);

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.show', $acople->tracto))
        ->assertInertia(fn ($page) => $page
            ->has('fotos.'.item('Pala')->id, 1)
            ->where('conteos.0.fecha', '2026-12-04')
            ->where('conteos.0.conductor', $acople->conductor->nombre_completo)
            ->where('conteos.0.detalles', fn ($detalles): bool => collect($detalles)->contains(
                fn (array $detalle): bool => $detalle['item'] === 'Pala' && $detalle['fotos_del'] === '2026-12-01' && count($detalle['fotos']) === 1
            ))
        );

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.levantamiento', $acople->tracto))
        ->assertInertia(fn ($page) => $page
            ->where('unidad.carreta.id', $acople->carreta_id)
            ->where('unidad.conductor', $acople->conductor->nombre_completo)
            ->where('anteriores.'.item('Pala')->id.'.fecha', '2026-12-01')
        );
});

it('says what is pending when the driver or the trailer changes', function (): void {
    $acople = Acople::factory()->create();
    $tracto = $acople->tracto;
    levantar($tracto, ['Pala' => [1, 0]])->assertSessionHasNoErrors()->assertRedirect();

    $pendiente = fn (): ?string => actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.show', $tracto))
        ->viewData('page')['props']['pendiente'];

    expect($pendiente())->toBeNull();

    $nuevo = Conductor::factory()->create();
    app(AcoplesDeUnidades::class)->cambiar($tracto, $acople->carreta_id, $nuevo->id, CarbonImmutable::parse('2026-12-03'));

    expect($pendiente())->toBe('conductor');

    app(AcoplesDeUnidades::class)->cambiar($tracto, Vehiculo::factory()->carreta()->create()->id, $nuevo->id, CarbonImmutable::parse('2026-12-04'));

    expect($pendiente())->toBe('ambos');

    // El repaso con el conductor y la carreta nuevos la deja al día.
    levantar($tracto, ['Pala' => [1, 0]], '2026-12-05')->assertSessionHasNoErrors()->assertRedirect();

    expect($pendiente())->toBeNull()
        ->and(ConteoEquipamiento::query()->latest('id')->first()->conductor_id)->toBe($nuevo->id);

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.index'))
        ->assertInertia(fn ($page) => $page->where('unidades.0.pendiente', null));
});

it('lifts a coupled trailer only together with its tractor', function (): void {
    $acople = Acople::factory()->create();

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.levantamiento', $acople->carreta))
        ->assertRedirect(route('mantenimiento.equipamiento.levantamiento', $acople->tracto_id));

    levantar($acople->carreta, ['Faja de 4" con chicharra' => [8, 0]])->assertSessionHasErrors('items');

    expect(ConteoEquipamiento::query()->count())->toBe(0);
});
