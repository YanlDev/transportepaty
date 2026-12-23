<?php

use App\Enums\SentidoTramo;
use App\Models\Conductor;
use App\Models\ParadaVuelta;
use App\Models\Vehiculo;
use App\Models\Viaje;
use App\Models\Vuelta;

use function Pest\Laravel\getJson;

beforeEach(function () {
    config(['services.monitor_flota.token' => 'token-de-prueba']);
});

function conToken(): array
{
    return ['Authorization' => 'Bearer token-de-prueba'];
}

it('rechaza sin token, con token equivocado o sin token configurado', function () {
    Vehiculo::factory()->create(['placa' => 'BJF-934']);

    getJson('/api/v1/unidades/BJF934')->assertUnauthorized();
    getJson('/api/v1/unidades/BJF934', ['Authorization' => 'Bearer otro'])->assertUnauthorized();

    config(['services.monitor_flota.token' => null]);
    getJson('/api/v1/unidades/BJF934', conToken())->assertUnauthorized();
});

it('encuentra la unidad con o sin guion y devuelve su ticket abierto con las GR', function () {
    $tracto = Vehiculo::factory()->create(['placa' => 'BJF-934']);
    $carreta = Vehiculo::factory()->carreta()->create(['placa' => 'T4X-120']);
    $conductor = Conductor::factory()->create(['nombres' => 'Edgar', 'apellidos' => 'Quispe', 'telefono' => '987654321']);

    $vuelta = Vuelta::factory()->create([
        'tracto_id' => $tracto->id, 'carreta_id' => $carreta->id, 'conductor_id' => $conductor->id,
        'estado' => 'en_curso', 'inicio' => '2026-12-20',
    ]);
    $parada = ParadaVuelta::factory()->create(['vuelta_id' => $vuelta->id, 'sentido' => SentidoTramo::Ida, 'orden' => 1]);
    Viaje::factory()->create([
        'tracto_id' => $tracto->id, 'placa_tracto' => 'BJF-934', 'parada_vuelta_id' => $parada->id,
        'numero_gr' => 'T001-123', 'fecha_traslado' => '2026-12-20', 'cliente' => 'MINSUR',
        'tipo_carga' => 'concentrado', 'peso' => 30.021, 'unidad_peso' => 'TNE',
        'remitente' => 'MINSUR S.A.', 'destinatario' => 'IMPALA TERMINALS PERU S.A.C.',
        'guias_remitente' => [['numero' => 'T007 - 10694', 'ruc' => '20100136741']],
    ]);

    getJson('/api/v1/unidades/bjf934', conToken())
        ->assertOk()
        ->assertJsonPath('vehiculo.placa', 'BJF-934')
        ->assertJsonPath('vuelta.estado', 'en_curso')
        ->assertJsonPath('vuelta.carreta', 'T4X-120')
        ->assertJsonPath('vuelta.conductor.nombre', 'Edgar Quispe')
        ->assertJsonPath('vuelta.conductor.telefono', '987654321')
        ->assertJsonPath('vuelta.viajes.0.numero_gr', 'T001-123')
        ->assertJsonPath('vuelta.viajes.0.carga', ['tipo' => 'concentrado', 'nombre' => 'Concentrado'])
        ->assertJsonPath('vuelta.viajes.0.peso', 30.021)
        ->assertJsonPath('vuelta.viajes.0.remitente', 'MINSUR S.A.')
        ->assertJsonPath('vuelta.viajes.0.destinatario', 'IMPALA TERMINALS PERU S.A.C.')
        ->assertJsonPath('vuelta.viajes.0.guias_remitente', ['T007 - 10694'])
        ->assertJsonPath('ultimo_viaje.numero_gr', 'T001-123');

    // La carreta también encuentra el ticket
    getJson('/api/v1/unidades/T4X-120', conToken())->assertOk()->assertJsonPath('vuelta.tracto', 'BJF-934');
});

it('sin ticket abierto devuelve la última GR de la unidad', function () {
    $tracto = Vehiculo::factory()->create(['placa' => 'VEP-771']);
    Viaje::factory()->create(['tracto_id' => $tracto->id, 'placa_tracto' => 'VEP-771', 'numero_gr' => 'T001-1', 'fecha_traslado' => '2026-11-01']);
    Viaje::factory()->create(['tracto_id' => $tracto->id, 'placa_tracto' => 'VEP-771', 'numero_gr' => 'T001-2', 'fecha_traslado' => '2026-12-01']);

    getJson('/api/v1/unidades/VEP771', conToken())
        ->assertOk()
        ->assertJsonPath('vuelta', null)
        ->assertJsonPath('ultimo_viaje.numero_gr', 'T001-2');
});

it('responde 404 si la placa no existe', function () {
    getJson('/api/v1/unidades/ZZZ999', conToken())->assertNotFound();
});

it('lista los tickets programados y en curso, no los cerrados', function () {
    $tracto = Vehiculo::factory()->create(['placa' => 'AAA-111']);
    Vuelta::factory()->programada()->create(['tracto_id' => $tracto->id]);
    Vuelta::factory()->create(['tracto_id' => $tracto->id, 'estado' => 'cerrada']);

    getJson('/api/v1/vueltas-abiertas', conToken())
        ->assertOk()
        ->assertJsonCount(1, 'vueltas')
        ->assertJsonPath('vueltas.0.tracto', 'AAA-111');
});

it('lista los vehículos con su tipo de caja', function () {
    $automatico = Vehiculo::factory()->create(['placa' => 'AUT-111', 'caja' => 'automatica']);
    $conductor = Conductor::factory()->create(['telefono' => '911222333']);
    Viaje::factory()->create(['tracto_id' => $automatico->id, 'numero_gr' => 'T001-1', 'fecha_traslado' => '2026-11-01', 'tipo_carga' => 'escoria']);
    Viaje::factory()->create(['tracto_id' => $automatico->id, 'numero_gr' => 'T001-2', 'fecha_traslado' => '2026-12-01', 'tipo_carga' => 'metalico', 'conductor_id' => $conductor->id]);
    Vehiculo::factory()->create(['placa' => 'MEC-222', 'caja' => 'mecanica']);
    Vehiculo::factory()->carreta()->create(['placa' => 'CAR-333', 'caja' => null]);

    getJson('/api/v1/vehiculos', conToken())
        ->assertOk()
        ->assertJsonCount(3, 'vehiculos')
        ->assertJsonPath('vehiculos.0.placa', 'AUT-111')
        ->assertJsonPath('vehiculos.0.caja', 'automatica')
        ->assertJsonPath('vehiculos.0.ultima_gr.numero_gr', 'T001-2')
        ->assertJsonPath('vehiculos.0.ultima_gr.carga.tipo', 'metalico')
        ->assertJsonPath('vehiculos.0.ultima_gr.conductor_telefono', '911222333')
        ->assertJsonPath('vehiculos.1.caja', null)
        ->assertJsonPath('vehiculos.2.ultima_gr', null)
        ->assertJsonPath('vehiculos.2.caja', 'mecanica');

    getJson('/api/v1/vehiculos')->assertUnauthorized();
});

it('lista los conductores activos con su última GR, sin datos personales de más', function () {
    $tracto = Vehiculo::factory()->create(['placa' => 'BJF-934']);
    $edgar = Conductor::factory()->create(['nombres' => 'Edgar', 'apellidos' => 'Apaza', 'documento' => '40112233', 'telefono' => '987654321', 'externo' => true]);
    Conductor::factory()->create(['nombres' => 'Luis', 'apellidos' => 'Zapata']);
    Conductor::factory()->inactivo()->create(['apellidos' => 'Baja']);
    Viaje::factory()->create(['tracto_id' => $tracto->id, 'conductor_id' => $edgar->id, 'numero_gr' => 'T001-1', 'fecha_traslado' => '2026-11-01']);
    Viaje::factory()->create(['tracto_id' => $tracto->id, 'conductor_id' => $edgar->id, 'numero_gr' => 'T001-2', 'fecha_traslado' => '2026-12-01', 'tipo_carga' => 'metalico']);

    $respuesta = getJson('/api/v1/conductores', conToken())
        ->assertOk()
        ->assertJsonCount(2, 'conductores')
        ->assertJsonPath('conductores.0.nombre', 'Edgar Apaza')
        ->assertJsonPath('conductores.0.documento', '40112233')
        ->assertJsonPath('conductores.0.telefono', '987654321')
        ->assertJsonPath('conductores.0.externo', true)
        ->assertJsonPath('conductores.0.ultima_gr.numero_gr', 'T001-2')
        ->assertJsonPath('conductores.0.ultima_gr.carga.tipo', 'metalico')
        ->assertJsonPath('conductores.1.ultima_gr', null);

    expect($respuesta->json('conductores.0'))->not->toHaveKeys(['email', 'fecha_nacimiento']);

    getJson('/api/v1/conductores')->assertUnauthorized();
});
