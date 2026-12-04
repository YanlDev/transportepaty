<?php

use App\Enums\EstadoVuelta;
use App\Enums\OrigenVuelta;
use App\Enums\SentidoTramo;
use App\Enums\TipoCarga;
use App\Enums\TipoVehiculo;
use App\Enums\TipoVuelta;
use App\Enums\ZonaRuta;
use App\Models\Abastecimiento;
use App\Models\Conductor;
use App\Models\ParadaVuelta;
use App\Models\RevisionTaller;
use App\Models\Vehiculo;
use App\Models\Viaje;
use App\Models\Vuelta;
use App\Services\AsignadorVueltas;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    foreach (['admin', 'visor', 'contador'] as $role) {
        Role::findOrCreate($role, 'web');
    }
});

it('redirects guests to login', function (): void {
    $this->get(route('vueltas.index'))->assertRedirect(route('login'));
});

it('is read by whoever reads the programación', function (): void {
    actingAs(actorConRol('rrhh'))
        ->get(route('vueltas.index'))
        ->assertForbidden();

    actingAs(actorConRol('rrhh')->givePermissionTo('programacion.ver'))
        ->get(route('vueltas.index'))
        ->assertSuccessful();
});

/**
 * Cada vuelta en su etapa. Una en curso está en ida hasta que su regreso
 * tiene GR, en vuelta hasta que alguien registra la llegada a la base, y
 * ahí queda en base, disponible para la siguiente.
 */
it('places each trip in its stage on the board', function (): void {
    $guiaEn = function (Vuelta $vuelta, SentidoTramo $sentido, ZonaRuta $origen, ZonaRuta $destino, string $fecha): void {
        $parada = ParadaVuelta::factory()->create([
            'vuelta_id' => $vuelta->id, 'sentido' => $sentido, 'orden' => $vuelta->paradas()->count() + 1,
            'zona_origen' => $origen, 'zona_destino' => $destino,
            'lugar_origen' => $origen->label(), 'lugar_destino' => $destino->label(),
        ]);
        Viaje::factory()->create(['tracto_id' => null, 'fecha_traslado' => $fecha])
            ->forceFill(['parada_vuelta_id' => $parada->id])->save();
    };

    $programada = Vuelta::factory()->programada()->create(['inicio' => now()->addDay()->toDateString()]);
    $bajando = Vuelta::factory()->create(['inicio' => now()->subDays(2)->toDateString()]);
    $guiaEn($bajando, SentidoTramo::Ida, ZonaRuta::Mina, ZonaRuta::Pisco, now()->subDays(2)->toDateString());
    $subiendo = Vuelta::factory()->create(['inicio' => now()->subDays(8)->toDateString()]);
    $guiaEn($subiendo, SentidoTramo::Regreso, ZonaRuta::Lima, ZonaRuta::Arequipa, now()->subDays(1)->toDateString());
    $llego = Vuelta::factory()->create(['inicio' => now()->subDays(12)->toDateString(), 'llegada_el' => now()->subDay()->toDateString()]);
    $guiaEn($llego, SentidoTramo::Regreso, ZonaRuta::Lima, ZonaRuta::Juliaca, now()->subDays(4)->toDateString());
    $cerrada = Vuelta::factory()->create(['estado' => EstadoVuelta::Cerrada, 'inicio' => now()->subDays(15)->toDateString(), 'fin' => now()->subDay()->toDateString()]);
    $parada = Vuelta::factory()->create(['estado' => EstadoVuelta::Cerrada, 'inicio' => now()->subDays(60)->toDateString(), 'fin' => now()->subDays(45)->toDateString()]);
    // Llegó a la base y ya tiene la siguiente programada, pero el ticket
    // sigue abierto (falta liquidarlo): se ven los dos.
    $conSiguiente = Vuelta::factory()->create(['inicio' => now()->subDays(12)->toDateString(), 'llegada_el' => now()->subDay()->toDateString()]);
    $guiaEn($conSiguiente, SentidoTramo::Regreso, ZonaRuta::Pisco, ZonaRuta::Mina, now()->subDays(3)->toDateString());
    $siguiente = Vuelta::factory()->programada()->create(['tracto_id' => $conSiguiente->tracto_id, 'inicio' => now()->addDays(2)->toDateString()]);
    // Cerrada, y la unidad ya tiene la siguiente programada: se ve una vez.
    $cerradaConSiguiente = Vuelta::factory()->programada()->create(['inicio' => now()->addDays(2)->toDateString()]);
    $yaCerrada = Vuelta::factory()->create(['tracto_id' => $cerradaConSiguiente->tracto_id, 'estado' => EstadoVuelta::Cerrada, 'inicio' => now()->subDays(15)->toDateString(), 'fin' => now()->subDay()->toDateString()]);

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('vueltas/index')
            ->where('tablero', function ($tablero) use ($programada, $bajando, $subiendo, $llego, $cerrada, $parada, $conSiguiente, $siguiente, $cerradaConSiguiente, $yaCerrada): bool {
                $etapas = collect($tablero)->pluck('etapa', 'id');

                return $etapas->get($programada->id) === 'programada'
                    && $etapas->get($bajando->id) === 'en_ida'
                    && $etapas->get($subiendo->id) === 'en_vuelta'
                    && $etapas->get($llego->id) === 'en_base'
                    && $etapas->get($cerrada->id) === 'en_base'
                    && $etapas->get($siguiente->id) === 'programada'
                    && ! $etapas->has($parada->id)
                    && $etapas->get($conSiguiente->id) === 'en_base'
                    && $etapas->get($cerradaConSiguiente->id) === 'programada'
                    && ! $etapas->has($yaCerrada->id)
                    // Se registró que llegó ayer.
                    && collect($tablero)->firstWhere('id', $llego->id)['dias_en_base'] === 1
                    && collect($tablero)->firstWhere('id', $bajando->id)['dias_en_ruta'] === 3
                    && collect($tablero)->firstWhere('id', $bajando->id)['actual']['texto'] === 'Mina San Rafael → Pisco';
            }));
});

/**
 * La lista de programación: el ticket más nuevo arriba, aunque salga antes,
 * y cada uno con todos sus pasos para la barra de avance.
 */
it('lists the board from the newest ticket, with every step for the progress bar', function (): void {
    $antiguo = Vuelta::factory()->programada()->create(['inicio' => now()->addDays(3)->toDateString()]);
    $nuevo = Vuelta::factory()->programada()->create(['inicio' => now()->addDay()->toDateString()]);

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('tablero.0.id', $nuevo->id)
            ->where('tablero.1.id', $antiguo->id)
            ->where('tablero.0.avance.0', ['clave' => 'programado', 'titulo' => 'Programado', 'estado' => 'hecho'])
            ->where('tablero.0.avance.1.clave', 'taller')
            ->where('tablero.0.siguiente.clave', 'taller'));
});

/**
 * A un ticket que ya salió se le programa después la carga de retorno: el
 * tablero dice cuándo, para que la lista lo suba con lo recién programado.
 */
it('tells when the last pending stop of a ticket was programmed', function (): void {
    $enRuta = Vuelta::factory()->create(['origen' => OrigenVuelta::Programacion, 'inicio' => '2026-11-18']);
    $ida = ParadaVuelta::factory()->create(['vuelta_id' => $enRuta->id, 'sentido' => SentidoTramo::Ida, 'orden' => 1]);
    Viaje::factory()->create(['tracto_id' => null])->forceFill(['parada_vuelta_id' => $ida->id])->save();

    $sinRetorno = Vuelta::factory()->create(['origen' => OrigenVuelta::Programacion, 'inicio' => '2026-11-18']);
    $hecha = ParadaVuelta::factory()->create(['vuelta_id' => $sinRetorno->id, 'sentido' => SentidoTramo::Ida, 'orden' => 1]);
    Viaje::factory()->create(['tracto_id' => null])->forceFill(['parada_vuelta_id' => $hecha->id])->save();

    $this->travelTo('2026-11-24 18:34:00');
    ParadaVuelta::factory()->create([
        'vuelta_id' => $enRuta->id, 'sentido' => SentidoTramo::Regreso, 'orden' => 2,
        'zona_origen' => ZonaRuta::Lima, 'zona_destino' => ZonaRuta::Mina, 'tipo_carga' => TipoCarga::Materiales,
        'lugar_origen' => null, 'lugar_destino' => null, 'cliente' => null, 'fecha' => null,
    ]);

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('tablero', function ($tablero) use ($enRuta, $sinRetorno): bool {
                $filas = collect($tablero)->keyBy('id');

                return str_starts_with((string) $filas[$enRuta->id]['programado_en'], '2026-11-24T')
                    && $filas[$sinRetorno->id]['programado_en'] === null;
            }));
});

it('lists the history of a unit with the GR of each stop', function (): void {
    $parada = ParadaVuelta::factory()->create();
    // Sin tracto para que no se asigne sola: se engancha a mano.
    $guia = Viaje::factory()->create(['tracto_id' => null]);
    $guia->forceFill(['parada_vuelta_id' => $parada->id])->save();

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.unidad', $parada->vuelta->tracto_id))
        ->assertInertia(fn (Assert $page) => $page
            ->component('vueltas/unidad')
            ->has('vueltas', 1)
            ->where('vueltas.0.regreso.0.guias.0.numero_gr', $guia->numero_gr));
});

it('continues a stop from the real place where the previous one ended', function (): void {
    $vuelta = Vuelta::factory()->create();
    ParadaVuelta::factory()->create([
        'vuelta_id' => $vuelta->id, 'sentido' => SentidoTramo::Ida, 'orden' => 1,
        'zona_origen' => ZonaRuta::Mina, 'zona_destino' => ZonaRuta::Pisco,
        'lugar_origen' => 'Antauta', 'lugar_destino' => 'Paracas', 'tipo_carga' => TipoCarga::Concentrado,
    ]);
    ParadaVuelta::factory()->create([
        'vuelta_id' => $vuelta->id, 'sentido' => SentidoTramo::Ida, 'orden' => 2,
        'zona_origen' => ZonaRuta::Pisco, 'zona_destino' => ZonaRuta::Lima,
        'lugar_origen' => null, 'lugar_destino' => null, 'tipo_carga' => TipoCarga::Vacio,
    ]);

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.unidad', $vuelta->tracto_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('vueltas.0.ida.1.origen', 'Paracas')
            ->where('vueltas.0.ida.1.destino', 'Lima'));
});

/**
 * Lo que manda el formulario para la plantilla de escoria: baja con
 * concentrado y sube con escoria desde Pisco.
 *
 * @return array<string, mixed>
 */
function vueltaDelFormulario(int $tractoId, array $cambios = []): array
{
    $datos = [
        'tracto_id' => $tractoId,
        'carreta_id' => null,
        'conductor_id' => null,
        'inicio' => '2026-10-28',
        'paradas' => [
            // El regreso viene primero a propósito: se guarda igual en orden.
            ['sentido' => 'regreso', 'zona_origen' => 'pisco', 'zona_destino' => 'mina', 'tipo_carga' => 'escoria'],
            ['sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado'],
        ],
        ...$cambios,
    ];

    // Las rutas salen de las paradas que se manden, salvo que el test diga
    // otras.
    return ['rutas' => rutasParaProgramar($datos['paradas']), ...$datos];
}

it('programs a trip with its stops, outbound leg first', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    $anterior = Vuelta::factory()->create(['tracto_id' => $tracto->id, 'inicio' => '2026-10-10', 'llegada_el' => '2026-10-20']);

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.store'), vueltaDelFormulario($tracto->id))
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'success');

    $vuelta = Vuelta::query()->where('origen', OrigenVuelta::Programacion)->sole();

    expect($vuelta->estado)->toBe(EstadoVuelta::Programada)
        ->and($vuelta->tipo)->toBe(TipoVuelta::Mina)
        ->and($vuelta->inicio->toDateString())->toBe('2026-10-28')
        ->and($vuelta->paradas->pluck('tipo_carga')->all())->toBe([TipoCarga::Concentrado, TipoCarga::Escoria])
        // Programar la siguiente no cierra la anterior: eso es de la
        // liquidación.
        ->and($anterior->fresh()->estado)->toBe(EstadoVuelta::EnCurso);
});

it('checks the stops of a programmed trip', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.store'), vueltaDelFormulario($tracto->id, [
            'paradas' => [['sentido' => 'ida', 'zona_origen' => 'marte', 'zona_destino' => 'mina', 'tipo_carga' => 'escoria']],
        ]))
        ->assertSessionHasErrors(['paradas.0.zona_origen']);

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.store'), vueltaDelFormulario($tracto->id, ['paradas' => []]))
        ->assertSessionHasErrors(['paradas']);
});

it('only lets whoever programs create trips', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);

    actingAs(actorConRol('contador')->givePermissionTo('programacion.ver'))
        ->post(route('vueltas.store'), vueltaDelFormulario($tracto->id))
        ->assertForbidden();
});

it('edits what has not happened yet and keeps the stops with GR', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    actingAs(actorConRol('admin'))->post(route('vueltas.store'), vueltaDelFormulario($tracto->id));
    $vuelta = Vuelta::query()->where('origen', OrigenVuelta::Programacion)->sole();
    [$concentrado, $escoria] = $vuelta->paradas->all();

    // Se asigna la GR de la escoria: esa parada ya pasó.
    app(AsignadorVueltas::class)->asignar(Viaje::factory()->create([
        'tracto_id' => $tracto->id, 'fecha_traslado' => '2026-10-28', 'fecha_emision' => '2026-10-28',
        'origen' => 'KM 245 - PARACAS - PISCO - ICA', 'destino' => 'SAN RAFAEL - ANTAUTA - MELGAR - PUNO',
        'tipo_carga' => TipoCarga::Escoria,
    ]), $vuelta, $escoria, SentidoTramo::Regreso, actorConRol('admin'));

    // En el formulario se suma el metálico a la ida. La escoria viaja con
    // su id e intenta cambiarse: no debe tocarse.
    actingAs(actorConRol('admin'))
        ->put(route('vueltas.update', $vuelta), vueltaDelFormulario($tracto->id, ['paradas' => [
            ['id' => $concentrado->id, 'sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado'],
            ['sentido' => 'ida', 'zona_origen' => 'pisco', 'zona_destino' => 'lima', 'tipo_carga' => 'metalico'],
            ['id' => $escoria->id, 'sentido' => 'regreso', 'zona_origen' => 'lima', 'zona_destino' => 'mina', 'tipo_carga' => 'materiales'],
        ]]))
        ->assertRedirect();

    $paradas = $vuelta->fresh()->paradas;

    expect($paradas->pluck('tipo_carga')->all())->toBe([TipoCarga::Concentrado, TipoCarga::Metalico, TipoCarga::Escoria])
        ->and($paradas->last()->zona_origen)->toBe(ZonaRuta::Pisco)
        ->and($vuelta->fresh()->estado)->toBe(EstadoVuelta::EnCurso);
});

it('removes a programmed trip only while it has no GR', function (): void {
    $sinGuias = Vuelta::factory()->programada()->create();
    ParadaVuelta::factory()->create(['vuelta_id' => $sinGuias->id]);

    actingAs(actorConRol('admin'))->delete(route('vueltas.destroy', $sinGuias))->assertRedirect();
    expect($sinGuias->fresh())->toBeNull();

    $conGuias = Vuelta::factory()->programada()->create();
    $parada = ParadaVuelta::factory()->create(['vuelta_id' => $conGuias->id]);
    Viaje::factory()->create(['tracto_id' => null])->forceFill(['parada_vuelta_id' => $parada->id])->save();

    actingAs(actorConRol('admin'))
        ->delete(route('vueltas.destroy', $conGuias))
        ->assertSessionHas('toast.type', 'error');
    expect($conGuias->fresh())->not->toBeNull();
});

it('does not edit the trips rebuilt from the GR', function (): void {
    $historial = Vuelta::factory()->create();

    actingAs(actorConRol('admin'))
        ->put(route('vueltas.update', $historial), vueltaDelFormulario($historial->tracto_id))
        ->assertForbidden();

    actingAs(actorConRol('admin'))
        ->delete(route('vueltas.destroy', $historial))
        ->assertForbidden();
});

it('programs the outbound leg first and the return when it is known', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);

    // Al salir solo se sabe la ida.
    actingAs(actorConRol('admin'))->post(route('vueltas.store'), vueltaDelFormulario($tracto->id, ['paradas' => [
        ['sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado'],
    ]]));
    $vuelta = Vuelta::query()->where('origen', OrigenVuelta::Programacion)->sole();
    expect($vuelta->paradas()->where('sentido', SentidoTramo::Regreso)->count())->toBe(0);

    // En Pisco se sabe: particular a Tacna, y de ahí sigue a Juliaca.
    $ida = $vuelta->paradas()->sole();
    actingAs(actorConRol('admin'))->put(route('vueltas.update', $vuelta), vueltaDelFormulario($tracto->id, ['paradas' => [
        ['id' => $ida->id, 'sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado'],
        ['sentido' => 'ida', 'zona_origen' => 'pisco', 'zona_destino' => 'lima', 'tipo_carga' => 'vacio'],
        ['sentido' => 'regreso', 'zona_origen' => 'lima', 'zona_destino' => 'tacna', 'lugar_destino' => 'Tacna', 'tipo_carga' => 'particular'],
        ['sentido' => 'regreso', 'zona_origen' => 'tacna', 'lugar_origen' => 'Tacna', 'zona_destino' => 'juliaca', 'tipo_carga' => 'vacio'],
    ]]))->assertRedirect();

    $regreso = $vuelta->fresh()->paradas->where('sentido', SentidoTramo::Regreso)->values();
    expect($regreso->pluck('lugar_destino')->all())->toBe(['Tacna', null])
        ->and($regreso[1]->lugar_origen)->toBe('Tacna')
        ->and($regreso[1]->zona_destino)->toBe(ZonaRuta::Juliaca);
});

it('fills the trailer and driver from the latest GR by date', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto, 'placa' => 'BYM-861']);
    $carretaNueva = Vehiculo::factory()->carreta()->create(['placa' => 'VDI-980']);
    $carretaVieja = Vehiculo::factory()->carreta()->create(['placa' => 'VDI-111']);

    // La más reciente por traslado se registró primero; la vieja, después.
    $conductor = Conductor::factory()->create();
    Viaje::factory()->create([
        'tracto_id' => $tracto->id, 'carreta_id' => $carretaNueva->id, 'placa_carreta' => 'VDI-980',
        'numero_gr' => 'EG03-00000020', 'fecha_traslado' => '2026-10-20', 'conductor_nombre' => 'MACHACA ALBERTO',
        'conductor_id' => $conductor->id,
    ]);
    Viaje::factory()->create([
        'tracto_id' => $tracto->id, 'carreta_id' => $carretaVieja->id, 'placa_carreta' => 'VDI-111',
        'numero_gr' => 'EG03-00000010', 'fecha_traslado' => '2026-10-01',
    ]);

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.index'))
        ->assertInertia(fn (Assert $page) => $page->where('tractos', function ($tractos) use ($tracto, $carretaNueva): bool {
            $unidad = collect($tractos)->firstWhere('id', $tracto->id);

            return $unidad['carreta_id'] === $carretaNueva->id
                && $unidad['ultima_gr']['numero'] === 'EG03-00000020'
                && $unidad['ultima_gr']['placa_carreta'] === 'VDI-980'
                && $unidad['ultima_gr']['conductor'] === 'MACHACA ALBERTO';
        })
            // Y al revés: elegir primero al conductor deja su unidad y carreta.
            ->where('conductores', function ($conductores) use ($conductor, $tracto, $carretaNueva): bool {
                $elegido = collect($conductores)->firstWhere('id', $conductor->id);

                return $elegido['tracto_id'] === $tracto->id && $elegido['carreta_id'] === $carretaNueva->id;
            }));
});

it('places a unit back in Juliaca when its last GR went to the south', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    Viaje::factory()->create([
        'tracto_id' => $tracto->id,
        'fecha_traslado' => '2026-10-20',
        'origen' => 'AV. ELMER FAUCETT 3348 - CALLAO - PROV. CONST. DEL CALLAO - PROV. CONST. DEL CALLAO',
        'destino' => 'CAR. TACNA ALTO PERU KM 88 - PALCA - TACNA - TACNA',
    ]);

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.index'))
        ->assertInertia(fn (Assert $page) => $page->where('tractos', function ($tractos) use ($tracto): bool {
            $unidad = collect($tractos)->firstWhere('id', $tracto->id);

            // De Tacna sigue a Juliaca: el ticket siguiente arranca ahí.
            return $unidad['zona_actual'] === 'juliaca' && $unidad['llego_a'] === 'Palca';
        }));
});

it('places a unit back in Juliaca when its last GR went up to the mine', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    Viaje::factory()->create([
        'tracto_id' => $tracto->id,
        'fecha_traslado' => '2026-10-20',
        'origen' => 'KM 245 - PARACAS - PISCO - ICA',
        'destino' => 'SAN RAFAEL - ANTAUTA - MELGAR - PUNO',
        'tipo_carga' => TipoCarga::Escoria,
    ]);

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.index'))
        ->assertInertia(fn (Assert $page) => $page->where('tractos', function ($tractos) use ($tracto): bool {
            $unidad = collect($tractos)->firstWhere('id', $tracto->id);

            // La escoria a la mina le alcanzó hasta Juliaca: el ticket
            // siguiente arranca ahí, subiendo con la carga que trae.
            return $unidad['zona_actual'] === 'juliaca'
                && $unidad['trae']['tipo_carga'] === 'escoria';
        }));
});

it('does not offer to continue a load that already leaves from Juliaca', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    Viaje::factory()->create([
        'tracto_id' => $tracto->id,
        'fecha_traslado' => '2026-11-06',
        'origen' => 'CAR. TAPARACHI NRO. 2.5 Z.I. PARQUE INDUSTRIAL - JULIACA - SAN ROMAN - PUNO',
        'destino' => 'SAN RAFAEL - ANTAUTA - MELGAR - PUNO',
        'tipo_carga' => TipoCarga::Materiales,
    ]);

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.index'))
        ->assertInertia(fn (Assert $page) => $page->where('tractos', function ($tractos) use ($tracto): bool {
            // Minsur carga en Juliaca: es la subida con carga nueva de este
            // ticket, con su propia GR, no la carga del anterior.
            return collect($tractos)->firstWhere('id', $tracto->id)['trae'] === null;
        }));
});

it('rejects a stop that starts and ends in the same zone', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.store'), vueltaDelFormulario($tracto->id, ['paradas' => [
            ['sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado'],
            ['sentido' => 'ida', 'zona_origen' => 'pisco', 'zona_destino' => 'pisco', 'tipo_carga' => 'metalico'],
        ]]))
        ->assertSessionHasErrors(['paradas.1.zona_destino'])
        ->assertSessionDoesntHaveErrors(['paradas.0.zona_destino']);
});

it('accepts a stop inside the same zone when the places differ', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.store'), vueltaDelFormulario($tracto->id, ['paradas' => [
            ['sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado'],
            ['sentido' => 'regreso', 'zona_origen' => 'pisco', 'zona_destino' => 'arequipa', 'tipo_carga' => 'particular', 'lugar_destino' => 'Arequipa'],
            ['sentido' => 'regreso', 'zona_origen' => 'arequipa', 'zona_destino' => 'arequipa', 'tipo_carga' => 'particular', 'lugar_origen' => 'Arequipa', 'lugar_destino' => 'Camaná'],
        ]]))
        ->assertSessionHasNoErrors();
});

it('does not program a second pending trip for the same unit', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    actingAs(actorConRol('admin'))->post(route('vueltas.store'), vueltaDelFormulario($tracto->id));
    $vuelta = Vuelta::query()->where('origen', OrigenVuelta::Programacion)->sole();

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.store'), vueltaDelFormulario($tracto->id, ['inicio' => '2026-10-30']))
        ->assertSessionHasErrors(['tracto_id']);

    // Editar la que ya está sí se puede.
    actingAs(actorConRol('admin'))
        ->put(route('vueltas.update', $vuelta), vueltaDelFormulario($tracto->id, ['inicio' => '2026-10-30']))
        ->assertSessionHasNoErrors();

    expect(Vuelta::query()->where('origen', OrigenVuelta::Programacion)->count())->toBe(1);
});

it('does not pick a unit, trailer or driver that is out of service', function (): void {
    $tracto = Vehiculo::factory()->enMantenimiento()->create(['tipo' => TipoVehiculo::Tracto]);
    $carreta = Vehiculo::factory()->enMantenimiento()->create(['tipo' => TipoVehiculo::Carreta]);
    $conductor = Conductor::factory()->create(['activo' => false]);

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.store'), vueltaDelFormulario($tracto->id, [
            'carreta_id' => $carreta->id,
            'conductor_id' => $conductor->id,
        ]))
        ->assertSessionHasErrors(['tracto_id', 'carreta_id', 'conductor_id']);
});

it('keeps the unit and driver a trip already had even if they went out of service', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    $conductor = Conductor::factory()->create();
    actingAs(actorConRol('admin'))->post(route('vueltas.store'), vueltaDelFormulario($tracto->id, ['conductor_id' => $conductor->id]));
    $vuelta = Vuelta::query()->where('origen', OrigenVuelta::Programacion)->sole();

    $conductor->update(['activo' => false]);

    actingAs(actorConRol('admin'))
        ->put(route('vueltas.update', $vuelta), vueltaDelFormulario($tracto->id, ['conductor_id' => $conductor->id]))
        ->assertSessionHasNoErrors();
});

it('does not move the departure after the first GR of the trip', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    actingAs(actorConRol('admin'))->post(route('vueltas.store'), vueltaDelFormulario($tracto->id));
    $vuelta = Vuelta::query()->where('origen', OrigenVuelta::Programacion)->sole();

    app(AsignadorVueltas::class)->asignar(Viaje::factory()->create([
        'tracto_id' => $tracto->id, 'fecha_traslado' => '2026-10-28', 'fecha_emision' => '2026-10-28',
        'origen' => 'SAN RAFAEL - ANTAUTA - MELGAR - PUNO', 'destino' => 'KM 245 - PARACAS - PISCO - ICA',
        'tipo_carga' => TipoCarga::Concentrado,
    ]), $vuelta, $vuelta->paradas->first(), SentidoTramo::Ida, actorConRol('admin'));

    actingAs(actorConRol('admin'))
        ->put(route('vueltas.update', $vuelta), vueltaDelFormulario($tracto->id, ['inicio' => '2026-11-02']))
        ->assertSessionHasErrors(['inicio']);

    // La víspera de la GR sí: la salida puede salir fechada un día antes.
    actingAs(actorConRol('admin'))
        ->put(route('vueltas.update', $vuelta), vueltaDelFormulario($tracto->id, ['inicio' => '2026-10-29']))
        ->assertSessionHasNoErrors();
});

it('does not remove a trip that already got fuel', function (): void {
    $vuelta = Vuelta::factory()->programada()->create();
    Abastecimiento::factory()->create(['vehiculo_id' => $vuelta->tracto_id, 'vuelta_id' => $vuelta->id]);

    actingAs(actorConRol('admin'))
        ->delete(route('vueltas.destroy', $vuelta))
        ->assertSessionHas('toast.type', 'error');

    expect($vuelta->fresh())->not->toBeNull();
});

it('does not move a ticket to another unit once it went through the workshop', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    $otro = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    actingAs(actorConRol('admin'))->post(route('vueltas.store'), vueltaDelFormulario($tracto->id))->assertSessionHasNoErrors();
    $vuelta = Vuelta::query()->sole();

    // Sin taller ni gastos, la placa todavía se corrige.
    actingAs(actorConRol('admin'))->put(route('vueltas.update', $vuelta), vueltaDelFormulario($otro->id))->assertSessionHasNoErrors();
    expect($vuelta->fresh()->tracto_id)->toBe($otro->id);

    // El OK de taller es de la unidad que se revisó.
    RevisionTaller::factory()->create(['vuelta_id' => $vuelta->id]);
    actingAs(actorConRol('admin'))->put(route('vueltas.update', $vuelta), vueltaDelFormulario($tracto->id))->assertSessionHasErrors('tracto_id');

    expect($vuelta->fresh()->tracto_id)->toBe($otro->id)
        ->and($vuelta->fresh()->tieneOkDeTaller())->toBeTrue();
});

it('freezes the routes of a leg that already has fuel', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto]);
    actingAs(actorConRol('admin'))->post(route('vueltas.store'), vueltaDelFormulario($tracto->id))->assertSessionHasNoErrors();
    $vuelta = Vuelta::query()->sole();
    Abastecimiento::factory()->paraVuelta($vuelta, SentidoTramo::Ida)->create(['galones' => 100]);

    // Quitar la ida (y su ruta) no se puede: ya tiene combustible.
    $soloRegreso = vueltaDelFormulario($tracto->id, ['paradas' => [
        ['sentido' => 'regreso', 'zona_origen' => 'pisco', 'zona_destino' => 'mina', 'tipo_carga' => 'escoria'],
    ]]);
    actingAs(actorConRol('admin'))->put(route('vueltas.update', $vuelta), $soloRegreso)->assertSessionHasErrors('rutas');
    expect($vuelta->fresh()->rutasDe(SentidoTramo::Ida))->toHaveCount(1);

    // Lo que no toca las rutas de la ida sí se edita.
    actingAs(actorConRol('admin'))->put(route('vueltas.update', $vuelta), vueltaDelFormulario($tracto->id, ['inicio' => '2026-10-27']))->assertSessionHasNoErrors();
    expect($vuelta->fresh()->inicio->toDateString())->toBe('2026-10-27');

    // Anulado el combustible, la ruta vuelve a poder cambiarse.
    Abastecimiento::query()->update(['anulado_at' => now()]);
    actingAs(actorConRol('admin'))->put(route('vueltas.update', $vuelta), $soloRegreso)->assertSessionHasNoErrors();
    expect($vuelta->fresh()->rutasDe(SentidoTramo::Ida))->toHaveCount(0);
});
