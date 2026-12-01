<?php

use App\Enums\EstadoVuelta;
use App\Enums\OrigenVuelta;
use App\Enums\SentidoTramo;
use App\Enums\TipoCarga;
use App\Enums\TipoVehiculo;
use App\Enums\ZonaRuta;
use App\Models\Factura;
use App\Models\ParadaVuelta;
use App\Models\RevisionTaller;
use App\Models\Vehiculo;
use App\Models\Viaje;
use App\Models\Vuelta;
use App\Services\PendientesDelInicio;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

/**
 * El Inicio con lo que le toca a cada quien: taller ve lo que espera
 * revisión, abastecimiento lo que sale sin combustible, programación lo que
 * hay que programar o cerrar, facturación las GR sin facturar.
 */
beforeEach(function (): void {
    foreach (['admin', 'contador'] as $rol) {
        Role::findOrCreate($rol, 'web');
    }
});

/**
 * Un ticket programado de la mina a Pisco con concentrado.
 */
function ticketMinaPisco(array $atributos = []): Vuelta
{
    $vuelta = Vuelta::factory()->programada()->create([
        'tracto_id' => Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto])->id,
        'inicio' => now()->toDateString(),
        ...$atributos,
    ]);
    ParadaVuelta::factory()->create([
        'vuelta_id' => $vuelta->id, 'sentido' => SentidoTramo::Ida, 'orden' => 1,
        'zona_origen' => ZonaRuta::Mina, 'zona_destino' => ZonaRuta::Pisco, 'tipo_carga' => TipoCarga::Concentrado,
        'lugar_origen' => null, 'lugar_destino' => null,
    ]);

    return $vuelta;
}

/**
 * @return array<string, array<string, mixed>>
 */
function pendientesDe(string $rol): array
{
    return collect(app(PendientesDelInicio::class)->para(actorConRol($rol)))->keyBy('clave')->all();
}

it('shows the workshop what waits for its OK', function (): void {
    $porRevisar = ticketMinaPisco();
    $enTaller = ticketMinaPisco();
    RevisionTaller::factory()->noApta()->create(['vuelta_id' => $enTaller->id]);

    $pendientes = pendientesDe('taller');

    expect(array_keys($pendientes))->toBe(['por_revisar', 'no_aptos'])
        ->and($pendientes['por_revisar']['cantidad'])->toBe(1)
        ->and($pendientes['por_revisar']['items'][0]['texto'])->toContain($porRevisar->codigo)
        ->and($pendientes['no_aptos']['cantidad'])->toBe(1);
});

it('shows fuel what leaves without its fuel, reviewed by the workshop or not, except what it found unfit', function (): void {
    $sinRevisar = ticketMinaPisco();
    $noApto = ticketMinaPisco();
    RevisionTaller::factory()->noApta()->create(['vuelta_id' => $noApto->id]);
    $apto = ticketMinaPisco();
    RevisionTaller::factory()->create(['vuelta_id' => $apto->id]);

    $pendientes = pendientesDe('abastecimiento');
    $textos = collect($pendientes)->pluck('items')->flatten(1)->pluck('texto')->implode(' ');

    expect($pendientes['combustible_ida']['cantidad'])->toBe(2)
        ->and($pendientes['combustible_vuelta']['cantidad'])->toBe(0)
        ->and($textos)->toContain($sinRevisar->codigo)
        ->and($textos)->toContain($apto->codigo)
        ->and($textos)->not->toContain($noApto->codigo);
});

it('shows programming the late departures, the returns to define, the late arrivals and what to settle', function (): void {
    ticketMinaPisco(['inicio' => now()->subDays(3)->toDateString()]);

    $enIda = ticketMinaPisco(['estado' => EstadoVuelta::EnCurso]);
    Viaje::factory()->create(['tracto_id' => null, 'fecha_traslado' => now()->subDay()->toDateString()])
        ->forceFill(['parada_vuelta_id' => $enIda->paradas()->first()->id])->save();

    $llego = ticketMinaPisco(['estado' => EstadoVuelta::EnCurso, 'origen' => OrigenVuelta::Programacion]);
    $regreso = ParadaVuelta::factory()->create([
        'vuelta_id' => $llego->id, 'sentido' => SentidoTramo::Regreso, 'orden' => 2,
        'zona_origen' => ZonaRuta::Pisco, 'zona_destino' => ZonaRuta::Mina, 'tipo_carga' => TipoCarga::Escoria,
    ]);
    Viaje::factory()->create(['tracto_id' => null, 'fecha_traslado' => now()->subDays(5)->toDateString()])
        ->forceFill(['parada_vuelta_id' => $regreso->id])->save();

    $pendientes = pendientesDe('admin');

    // Ya debía haber llegado, pero nadie registró la llegada.
    expect($pendientes['atrasadas']['cantidad'])->toBe(1)
        ->and($pendientes['regresos']['cantidad'])->toBe(1)
        ->and($pendientes['llegadas']['cantidad'])->toBe(1)
        ->and($pendientes['por_cerrar']['cantidad'])->toBe(0);

    $llego->update(['llegada_el' => now()->subDay()->toDateString()]);
    $pendientes = pendientesDe('admin');

    expect($pendientes['llegadas']['cantidad'])->toBe(0)
        ->and($pendientes['por_cerrar']['cantidad'])->toBe(1)
        ->and($pendientes['en_base']['cantidad'])->toBe(1);
});

it('shows programming the GR that wait for a ticket', function (): void {
    Viaje::factory()->create(['tracto_id' => null, 'numero_gr' => 'EG03-00099999']);
    Viaje::factory()->create(['tracto_id' => null, 'sin_ticket_at' => now(), 'motivo_sin_ticket' => 'En ruta']);

    $pendientes = pendientesDe('admin');

    expect($pendientes['guias_por_asignar']['cantidad'])->toBe(1)
        ->and($pendientes['guias_por_asignar']['items'][0]['texto'])->toContain('EG03-00099999');
});

it('shows billing the GR without invoice and the tickets to settle', function (): void {
    Viaje::factory()->count(2)->create(['tracto_id' => null]);

    $pendientes = pendientesDe('contador');

    expect(array_keys($pendientes))->toBe(['por_cerrar', 'sin_facturar', 'cobros_sin_entidad'])
        ->and($pendientes['sin_facturar']['cantidad'])->toBe(2)
        ->and($pendientes['sin_facturar']['href'])->toContain('estado=sin_facturar');
});

it('opens the dashboard with the month summary and without the list of pendientes', function (): void {
    actingAs(actorConRol('admin'))
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->component('dashboard')->has('metaConcentrado')->missing('pendientes'));
});

it('puts the count of each area next to its menu entry', function (): void {
    ticketMinaPisco();

    actingAs(actorConRol('taller'))
        ->get(route('taller.index'))
        ->assertInertia(fn (Assert $page) => $page->where('pendientesMenu', ['taller' => 1]));
});

/**
 * Una factura cobrada que no dice por dónde entró la plata no se puede cruzar
 * con el banco: se avisa en el inicio hasta que alguien le ponga la entidad.
 */
it('warns billing about the cobros that do not say where the money came in', function (): void {
    Factura::factory()->create(['numero' => 'E001-14363', 'fecha_pago' => '2026-09-16', 'cuenta_bancaria_id' => null]);
    Factura::factory()->pagada()->create();
    Factura::factory()->create(['fecha_pago' => null]);

    $pendiente = pendientesDe('contador')['cobros_sin_entidad'];

    expect($pendiente['cantidad'])->toBe(1)
        ->and($pendiente['tono'])->toBe('aviso')
        ->and($pendiente['items'][0]['texto'])->toBe('E001-14363')
        ->and($pendiente['href'])->toContain('estado=sin_entidad');
});
