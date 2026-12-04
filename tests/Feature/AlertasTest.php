<?php

use App\Enums\EstadoEnvio;
use App\Enums\EstadoVuelta;
use App\Enums\TipoAlerta;
use App\Enums\TipoCarga;
use App\Enums\TipoDocumento;
use App\Enums\TipoVehiculo;
use App\Jobs\EnviarAvisoWhatsapp;
use App\Models\AreaAviso;
use App\Models\Conductor;
use App\Models\ConfiguracionAlerta;
use App\Models\EnvioWhatsapp;
use App\Models\Factura;
use App\Models\RevisionTaller;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\VehiculoDocumento;
use App\Models\Viaje;
use App\Models\Vuelta;
use App\Services\Alertas;
use App\Services\AvisosPorWhatsapp;
use App\Services\ContactoWhatsapp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;

/**
 * Las alertas: el circuito del ticket avisa a quien le toca, por la campanita
 * y, si está configurado, por WhatsApp. Cada tipo se prende, se apaga y se
 * dirige desde la configuración.
 */
beforeEach(function (): void {
    config([
        'transpaty.whatsapp.url' => 'http://whatsapp.test',
        'transpaty.whatsapp.token' => 'token-de-prueba',
    ]);
    Queue::fake();
    // Los demás roles base los crea la migración de permisos; este no.
    Role::findOrCreate('operaciones', 'web');

    $this->tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto, 'placa' => 'VEP-897']);
});

function alertasDe(User $usuario): array
{
    return $usuario->fresh()->notifications->pluck('data.tipo')->all();
}

it('tells the workshop when a ticket is programmed, not whoever programmed it', function (): void {
    // El OK de salida lo da operaciones, que hace de taller.
    $taller = actorConRol('operaciones');
    $abastecimiento = actorConRol('abastecimiento');
    $programador = actorConRol('admin')->assignRole('operaciones');

    actingAs($programador)->post(route('vueltas.store'), [
        'tracto_id' => $this->tracto->id,
        'carreta_id' => null,
        'conductor_id' => null,
        'inicio' => now()->toDateString(),
        'paradas' => [['sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado']],
        'rutas' => [['sentido' => 'ida', 'ruta_id' => rutaDelCatalogo('Concentrado a Pisco')->id, 'variante_ruta_id' => null]],
    ])->assertSessionHasNoErrors();

    $alerta = $taller->fresh()->notifications->sole();

    expect($alerta->data['tipo'])->toBe('ticket_programado')
        ->and($alerta->data['mensaje'])->toContain('VEP-897')
        ->and($alerta->data['url'])->toBe(route('taller.index'))
        ->and(alertasDe($abastecimiento))->toBe([])
        // Quien lo hizo no se avisa a sí mismo, aunque tenga el rol.
        ->and(alertasDe($programador))->toBe([]);
});

it('tells supply when the workshop gives the OK and operations when it does not', function (): void {
    $abastecimiento = actorConRol('abastecimiento');
    $operaciones = actorConRol('operaciones');
    $vuelta = Vuelta::factory()->programada()->create(['tracto_id' => $this->tracto->id, 'inicio' => now()->toDateString()]);

    actingAs(actorConRol('taller'))->post(route('taller.store', $vuelta), ['resultado' => 'apto']);

    expect(alertasDe($abastecimiento))->toBe(['taller_apto'])
        ->and(alertasDe($operaciones))->toBe([]);

    actingAs(actorConRol('taller'))->post(route('taller.store', $vuelta), [
        'resultado' => 'no_apto',
        'disponible_estimado' => now()->addDay()->format('Y-m-d\TH:i'),
        'motivo' => 'Fuga de aire en la carreta',
    ]);

    $alerta = $operaciones->fresh()->notifications->sole();

    expect($alerta->data['tipo'])->toBe('taller_no_apto')
        ->and($alerta->data['mensaje'])->toContain('Motivo: Fuga de aire en la carreta')
        ->and($alerta->data['url'])->toBe(route('vueltas.show', $vuelta));
});

it('tells operations when the first GR is assigned to a programmed ticket, once', function (): void {
    $operaciones = actorConRol('operaciones');
    $vuelta = Vuelta::factory()->programada()->create(['tracto_id' => $this->tracto->id, 'inicio' => now()->toDateString()]);

    $guia = fn () => actingAs(actorConRol('admin'))->post(route('viajes.ticket.asignar', Viaje::factory()->create([
        'tracto_id' => $this->tracto->id,
        'fecha_traslado' => now()->toDateString(),
        'origen' => 'SAN RAFAEL - ANTAUTA - MELGAR - PUNO',
        'destino' => 'KM 245 - PARACAS - PISCO - ICA',
        'tipo_carga' => TipoCarga::Concentrado,
    ])), ['vuelta_id' => $vuelta->id, 'sentido' => 'ida'])->assertSessionHasNoErrors();

    $guia();
    $guia();

    expect($vuelta->fresh()->estado)->toBe(EstadoVuelta::EnCurso)
        ->and(alertasDe($operaciones))->toBe(['ticket_salio']);
});

it('tells accounting when a ticket gets closed', function (): void {
    $contador = actorConRol('facturacion');
    $vuelta = Vuelta::factory()->create(['tracto_id' => $this->tracto->id, 'llegada_el' => now()->toDateString()]);

    actingAs(actorConRol('admin'))->post(route('vueltas.cerrar', $vuelta))->assertSessionHas('toast.type', 'success');

    expect(alertasDe($contador))->toBe(['ticket_cerrado']);
});

it('sends nothing for an alert that is turned off', function (): void {
    $abastecimiento = actorConRol('abastecimiento');
    ConfiguracionAlerta::factory()->create(['tipo' => TipoAlerta::TallerApto, 'activa' => false, 'roles' => ['abastecimiento']]);
    $vuelta = Vuelta::factory()->programada()->create(['tracto_id' => $this->tracto->id]);

    actingAs(actorConRol('taller'))->post(route('taller.store', $vuelta), ['resultado' => 'apto']);

    expect(alertasDe($abastecimiento))->toBe([]);
});

it('also reaches people chosen one by one, and only once', function (): void {
    $gerente = actorConRol('gerencia');
    $abastecimiento = actorConRol('abastecimiento');
    ConfiguracionAlerta::factory()->create([
        'tipo' => TipoAlerta::TallerApto,
        'roles' => ['abastecimiento'],
        'usuarios' => [$gerente->id, $abastecimiento->id],
    ]);
    $vuelta = Vuelta::factory()->programada()->create(['tracto_id' => $this->tracto->id]);

    actingAs(actorConRol('taller'))->post(route('taller.store', $vuelta), ['resultado' => 'apto']);

    expect(alertasDe($gerente))->toBe(['taller_apto'])
        ->and(alertasDe($abastecimiento))->toBe(['taller_apto']);
});

it('queues WhatsApp for the users with a phone, and no longer for the area numbers', function (): void {
    $conCelular = actorConRol('abastecimiento');
    $conCelular->update(['celular' => '987654321']);
    $sinCelular = actorConRol('abastecimiento');
    // Los números de área eran de antes: lo que quedó guardado ya no cuenta.
    $area = AreaAviso::factory()->create(['nombre' => 'Grifo', 'numero' => '950301883']);
    ConfiguracionAlerta::factory()->create([
        'tipo' => TipoAlerta::TallerApto,
        'por_app' => false,
        'por_whatsapp' => true,
        'roles' => ['abastecimiento'],
        'areas' => [$area->id],
    ]);
    $vuelta = Vuelta::factory()->programada()->create(['tracto_id' => $this->tracto->id]);

    actingAs(actorConRol('taller'))->post(route('taller.store', $vuelta), ['resultado' => 'apto']);

    $envio = EnvioWhatsapp::query()->sole();

    expect($envio->numero)->toBe('51987654321')
        ->and($envio->tipo)->toBe(EnvioWhatsapp::TIPO_ALERTA)
        ->and($envio->alerta)->toBe('taller_apto')
        ->and($envio->user_id)->toBe($conCelular->id)
        ->and($envio->texto)->toContain('*Ticket '.$vuelta->codigo.' apto')
        // Sin la campanita prendida, no queda en la app.
        ->and(alertasDe($conCelular))->toBe([])
        ->and(alertasDe($sinCelular))->toBe([]);

    Queue::assertPushed(EnviarAvisoWhatsapp::class, 1);
});

it('sends the alert text as it was written when the worker gets to it', function (): void {
    Http::fake(['whatsapp.test/enviar' => Http::response(['id' => 'ALERTA1'])]);

    $envio = app(AvisosPorWhatsapp::class)->encolarAlerta(TipoAlerta::TallerApto, '51987654321', 'Juan', "🔔 *Ticket V-1 apto*\nVEP-897");
    app(AvisosPorWhatsapp::class)->mandar($envio);

    expect($envio->fresh()->estado)->toBe(EstadoEnvio::Enviado)
        ->and($envio->fresh()->mensaje_id)->toBe('ALERTA1');

    Http::assertSent(fn ($request): bool => $request['numero'] === '51987654321' && $request['texto'] === "🔔 *Ticket V-1 apto*\nVEP-897");
});

it('never breaks what triggered it when notifying fails', function (): void {
    actorConRol('abastecimiento')->update(['celular' => '987654321']);
    ConfiguracionAlerta::factory()->create(['tipo' => TipoAlerta::TallerApto, 'por_whatsapp' => true, 'roles' => ['abastecimiento']]);
    $this->mock(ContactoWhatsapp::class)->shouldReceive('numeroWhatsapp')->andThrow(new RuntimeException('WhatsApp caído'));
    $vuelta = Vuelta::factory()->programada()->create(['tracto_id' => $this->tracto->id]);

    // La revisión se guarda igual: la alerta es un extra, no una condición.
    actingAs(actorConRol('taller'))
        ->post(route('taller.store', $vuelta), ['resultado' => 'apto'])
        ->assertSessionHas('toast.type', 'success');

    expect(RevisionTaller::query()->count())->toBe(1);
});

it('lists my alerts, opens one marking it read and marks them all', function (): void {
    $yo = actorConRol('abastecimiento');
    $otro = actorConRol('abastecimiento');
    ConfiguracionAlerta::factory()->create(['tipo' => TipoAlerta::TallerApto, 'roles' => ['abastecimiento']]);

    foreach (Vuelta::factory()->programada()->count(2)->create(['tracto_id' => $this->tracto->id]) as $vuelta) {
        actingAs(actorConRol('taller'))->post(route('taller.store', $vuelta), ['resultado' => 'apto']);
    }

    actingAs($yo)
        ->get(route('alertas.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('alertas/index')
            ->has('alertas.data', 2)
            ->where('sinLeer', 2)
            ->where('alertas.data.0.tipo', 'taller_apto')
            ->where('alertas.data.0.leida', false)
            // La campanita viaja en todas las páginas.
            ->where('alertas.data.0.titulo', fn (string $titulo): bool => str_contains($titulo, 'apto')));

    $primera = $yo->notifications()->first();

    actingAs($yo)
        ->post(route('alertas.abrir', $primera->id))
        ->assertRedirect(route('abastecimiento.index'));

    expect($yo->unreadNotifications()->count())->toBe(1);

    // No se puede abrir la alerta de otro.
    actingAs($otro)->post(route('alertas.abrir', $primera->id))->assertNotFound();

    actingAs($yo)->post(route('alertas.leidas'))->assertRedirect();

    expect($yo->unreadNotifications()->count())->toBe(0)
        ->and($otro->unreadNotifications()->count())->toBe(2);
});

it('shares the bell with every page', function (): void {
    $yo = actorConRol('abastecimiento');
    ConfiguracionAlerta::factory()->create(['tipo' => TipoAlerta::TallerApto, 'roles' => ['abastecimiento']]);
    $vuelta = Vuelta::factory()->programada()->create(['tracto_id' => $this->tracto->id]);
    actingAs(actorConRol('taller'))->post(route('taller.store', $vuelta), ['resultado' => 'apto']);

    actingAs($yo)
        ->get(route('abastecimiento.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('campanita.sin_leer', 1)
            ->has('campanita.recientes', 1)
            ->where('campanita.recientes.0.tipo', 'taller_apto'));
});

it('lets only whoever may configure alerts see and change them', function (): void {
    actingAs(actorConRol('operaciones'))->get(route('alertas.configuracion'))->assertForbidden();

    actingAs(actorConRol('admin'))
        ->get(route('alertas.configuracion'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('configuracion/alertas')
            ->has('tipos', count(TipoAlerta::cases()))
            ->where('tipos.0.tipo', 'ticket_programado')
            // Sin configurar, salen con sus valores de fábrica.
            ->where('tipos.0.roles', ['operaciones'])
            ->where('tipos.0.por_app', true)
            ->where('tipos.0.por_whatsapp', false));
});

it('saves how an alert is sent and to whom', function (): void {
    $gerente = actorConRol('gerencia');

    actingAs(actorConRol('admin'))
        ->put(route('alertas.configuracion.update', TipoAlerta::TicketCerrado->value), [
            'activa' => true,
            'por_app' => true,
            'por_whatsapp' => true,
            'roles' => ['facturacion', 'gerencia'],
            'usuarios' => [$gerente->id],
        ])
        ->assertSessionHasNoErrors();

    $configuracion = ConfiguracionAlerta::para(TipoAlerta::TicketCerrado);

    expect($configuracion->exists)->toBeTrue()
        ->and($configuracion->por_whatsapp)->toBeTrue()
        ->and($configuracion->roles)->toBe(['facturacion', 'gerencia'])
        ->and($configuracion->usuarios)->toBe([$gerente->id])
        ->and($configuracion->hora)->toBeNull();
});

it('asks for the hour of a daily summary and rejects unknown roles', function (): void {
    actingAs(actorConRol('admin'))
        ->put(route('alertas.configuracion.update', TipoAlerta::DocumentosPorVencer->value), [
            'activa' => true, 'por_app' => true, 'por_whatsapp' => false,
            'roles' => ['inventado'], 'usuarios' => [], 'hora' => null,
        ])
        ->assertSessionHasErrors(['hora', 'roles.0']);
});

it('sends a test alert only to whoever asks for it', function (): void {
    $admin = actorConRol('admin');
    $taller = actorConRol('taller');

    actingAs($admin)
        ->post(route('alertas.configuracion.probar', TipoAlerta::TicketProgramado->value))
        ->assertSessionHas('toast.type', 'success');

    expect(alertasDe($admin))->toBe(['ticket_programado'])
        ->and(alertasDe($taller))->toBe([]);
});

it('keeps the phone of a user as digits and rejects one that is not a phone', function (): void {
    $usuario = User::factory()->create(['username' => 'jperez'])->assignRole('operaciones');

    actingAs(actorConRol('admin'))
        ->put(route('usuarios.update', $usuario), [
            'name' => $usuario->name,
            'username' => $usuario->username,
            'email' => null,
            'celular' => '987 654 321',
            'role' => 'operaciones',
            'permisos' => [],
        ])
        ->assertSessionHasNoErrors();

    expect($usuario->fresh()->celular)->toBe('987654321');

    actingAs(actorConRol('admin'))
        ->put(route('usuarios.update', $usuario), [
            'name' => $usuario->name,
            'username' => $usuario->username,
            'celular' => '123',
            'role' => 'operaciones',
            'permisos' => [],
        ])
        ->assertSessionHasErrors('celular');
});

it('sends the documents summary once a day, after its hour', function (): void {
    $admin = actorConRol('admin');
    $this->travelTo(CarbonImmutable::parse('2026-11-03 07:00', 'America/Lima'));
    VehiculoDocumento::query()->create([
        'vehiculo_id' => $this->tracto->id,
        'tipo' => TipoDocumento::Soat,
        'fecha_vencimiento' => '2026-11-01',
    ]);
    VehiculoDocumento::query()->create([
        'vehiculo_id' => $this->tracto->id,
        'tipo' => TipoDocumento::RevisionTecnicaCarga,
        'fecha_vencimiento' => '2026-11-10',
    ]);

    // Antes de las 07:30 no sale.
    artisan('transpaty:alertas-diarias');
    expect(alertasDe($admin))->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-11-03 07:31', 'America/Lima'));
    artisan('transpaty:alertas-diarias');
    artisan('transpaty:alertas-diarias');

    $alerta = $admin->fresh()->notifications->sole();

    expect($alerta->data['titulo'])->toBe('1 documento vencido y 1 por vencer')
        ->and($alerta->data['mensaje'])->toContain('VEP-897 · '.TipoDocumento::Soat->label().' · venció el 01/11')
        ->and($alerta->data['mensaje'])->toContain('vence el 10/11');

    // Al día siguiente vuelve a salir.
    $this->travelTo(CarbonImmutable::parse('2026-11-04 08:00', 'America/Lima'));
    artisan('transpaty:alertas-diarias');

    expect($admin->fresh()->notifications)->toHaveCount(2);
});

it('sends no summary when there is nothing to tell', function (): void {
    $admin = actorConRol('admin');
    $contador = actorConRol('facturacion');
    $this->travelTo(CarbonImmutable::parse('2026-11-03 09:00', 'America/Lima'));

    artisan('transpaty:alertas-diarias');

    expect(alertasDe($admin))->toBe([])
        ->and(alertasDe($contador))->toBe([]);
});

it('sends the overdue invoices to accounting with what is still owed', function (): void {
    $contador = actorConRol('facturacion');
    $this->travelTo(CarbonImmutable::parse('2026-11-03 09:00', 'America/Lima'));
    Factura::factory()->create([
        'numero' => 'E001-00100',
        'monto' => 7500,
        'fecha_emision' => '2026-09-01',
        'cliente_razon_social' => 'DECORA HOGAR S.R.L.',
    ]);
    // Cobrada del todo: no va.
    Factura::factory()->create([
        'monto' => 1000,
        'fecha_emision' => '2026-09-01',
        'fecha_pago' => '2026-09-20',
        'fecha_detraccion' => '2026-09-20',
    ]);

    artisan('transpaty:alertas-diarias');

    $alerta = $contador->fresh()->notifications->sole();

    expect($alerta->data['titulo'])->toBe('1 factura vencida sin cobrar')
        // Lo que debe es el neto: la detracción la deposita el cliente y no se le reclama.
        ->and($alerta->data['mensaje'])->toContain('E001-00100 · DECORA HOGAR S.R.L. · S/ 8,496.00');
});

it('sends the workshop its own WhatsApp message when a ticket is programmed', function (): void {
    $this->travelTo(Carbon::parse('2026-11-21 09:00:00'));

    $taller = actorConRol('taller');
    $taller->update(['celular' => '987654321']);
    ConfiguracionAlerta::factory()->create(['tipo' => TipoAlerta::TicketProgramado, 'por_app' => true, 'por_whatsapp' => true, 'roles' => ['taller']]);
    $carreta = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Carreta, 'placa' => 'BVA-997']);
    $conductor = Conductor::factory()->create(['nombres' => 'Fran Gregorio', 'apellidos' => 'Vilca Challapa']);

    actingAs(actorConRol('admin'))->post(route('vueltas.store'), [
        'tracto_id' => $this->tracto->id,
        'carreta_id' => $carreta->id,
        'conductor_id' => $conductor->id,
        'inicio' => '2026-11-22',
        'paradas' => [['sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado']],
        'rutas' => [['sentido' => 'ida', 'ruta_id' => rutaDelCatalogo('Concentrado a Pisco')->id, 'variante_ruta_id' => null]],
    ])->assertSessionHasNoErrors();

    $vuelta = Vuelta::query()->latest('id')->firstOrFail();
    $texto = EnvioWhatsapp::query()->sole()->texto;

    expect($texto)->toStartWith("🔧 *Revisión de taller pendiente*\nTicket *{$vuelta->codigo}* · sale *dom 22/11*\n\n🚛 *VEP-897* + carreta BVA-997\n👤 Fran Gregorio Vilca Challapa\n📍 ")
        ->and($texto)->toEndWith("\n\nDar el apto o no apto:\n".route('taller.index'))
        // La campanita sigue con su título corto.
        ->and($taller->fresh()->notifications->sole()->data['titulo'])->toContain("Ticket {$vuelta->codigo} programado");
});

it('does not nag about the revisión técnica of a unit too new to need one', function (): void {
    $admin = actorConRol('admin');
    $this->travelTo(CarbonImmutable::parse('2026-11-03 08:00', 'America/Lima'));

    $nueva = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto, 'placa' => 'VEP-779', 'anio' => 2026]);
    VehiculoDocumento::query()->create([
        'vehiculo_id' => $nueva->id,
        'tipo' => TipoDocumento::RevisionTecnicaCarga,
        'fecha_vencimiento' => '2026-10-10',
    ]);

    // Su SOAT vencido sí se avisa: solo la revisión técnica espera.
    VehiculoDocumento::query()->create([
        'vehiculo_id' => $nueva->id,
        'tipo' => TipoDocumento::Soat,
        'fecha_vencimiento' => '2026-11-01',
    ]);

    artisan('transpaty:alertas-diarias');

    $alerta = $admin->fresh()->notifications->sole();

    expect($alerta->data['titulo'])->toBe('1 documento vencido')
        ->and($alerta->data['mensaje'])->toContain('VEP-779 · '.TipoDocumento::Soat->label())
        ->and($alerta->data['mensaje'])->not->toContain(TipoDocumento::RevisionTecnicaCarga->label());
});

/**
 * Lo que manda el formulario del ticket con esas paradas.
 *
 * @param  list<array<string, mixed>>  $paradas
 * @return array<string, mixed>
 */
function ticketConParadas(int $tractoId, array $paradas): array
{
    return [
        'tracto_id' => $tractoId,
        'carreta_id' => null,
        'conductor_id' => null,
        'inicio' => now()->toDateString(),
        'paradas' => $paradas,
        'rutas' => rutasParaProgramar($paradas),
    ];
}

it('tells supply and operations when a load is added to a ticket that already exists', function (): void {
    $abastecimiento = actorConRol('abastecimiento');
    $operaciones = actorConRol('operaciones');
    $programador = actorConRol('admin');
    $concentrado = ['sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado'];

    actingAs($programador)->post(route('vueltas.store'), ticketConParadas($this->tracto->id, [$concentrado]))->assertSessionHasNoErrors();
    $vuelta = Vuelta::query()->latest('id')->firstOrFail();
    $concentrado['id'] = $vuelta->paradas()->sole()->id;
    // La del ticket programado ya se leyó: acá importa lo que viene después.
    $operaciones->notifications()->delete();

    // En Pisco se sabe: metálico al Callao, y de Lima sube vacía.
    $metalico = ['sentido' => 'ida', 'zona_origen' => 'pisco', 'zona_destino' => 'lima', 'tipo_carga' => 'metalico', 'cliente' => 'Minsur'];
    $regreso = ['sentido' => 'regreso', 'zona_origen' => 'lima', 'zona_destino' => 'juliaca', 'tipo_carga' => 'vacio'];

    actingAs($programador)
        ->put(route('vueltas.update', $vuelta), ticketConParadas($this->tracto->id, [$concentrado, $metalico, $regreso]))
        ->assertSessionHasNoErrors();

    $alerta = $abastecimiento->fresh()->notifications->sole();

    expect($alerta->data['tipo'])->toBe('carga_programada')
        // La vacía del regreso no es una carga: no cuenta.
        ->and($alerta->data['titulo'])->toBe("Ticket {$vuelta->codigo}: carga nueva (Pisco → Lima · Metálico)")
        ->and($alerta->data['mensaje'])->toBe("VEP-897\nIda: Pisco → Lima · Metálico · Minsur")
        ->and($alerta->data['url'])->toBe(route('vueltas.show', $vuelta))
        ->and(alertasDe($operaciones))->toBe(['carga_programada'])
        ->and(alertasDe($programador))->toBe([]);

    // Guardar de nuevo, o corregir un cliente, no avisa otra vez.
    [, $metalico['id'], $regreso['id']] = $vuelta->paradas()->pluck('id')->all();

    actingAs($programador)
        ->put(route('vueltas.update', $vuelta), ticketConParadas($this->tracto->id, [$concentrado, [...$metalico, 'cliente' => 'Minsur S.A.'], $regreso]))
        ->assertSessionHasNoErrors();

    expect(alertasDe($abastecimiento))->toBe(['carga_programada']);

    // La vacía del regreso ahora lleva carga: eso sí es una carga nueva.
    actingAs($programador)
        ->put(route('vueltas.update', $vuelta), ticketConParadas($this->tracto->id, [$concentrado, $metalico, [...$regreso, 'tipo_carga' => 'ransa']]))
        ->assertSessionHasNoErrors();

    expect(alertasDe($abastecimiento))->toBe(['carga_programada', 'carga_programada'])
        ->and($abastecimiento->fresh()->notifications->pluck('data.titulo'))
        ->toContain("Ticket {$vuelta->codigo}: carga nueva (Lima → Juliaca · Ransa)");
});

it('sends the new loads of the ticket by WhatsApp', function (): void {
    actorConRol('abastecimiento')->update(['celular' => '950301883']);
    ConfiguracionAlerta::factory()->create(['tipo' => TipoAlerta::CargaProgramada, 'por_app' => true, 'por_whatsapp' => true, 'roles' => ['abastecimiento']]);
    $carreta = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Carreta, 'placa' => 'BVA-997']);
    $conductor = Conductor::factory()->create(['nombres' => 'Fran Gregorio', 'apellidos' => 'Vilca Challapa']);
    $concentrado = ['sentido' => 'ida', 'zona_origen' => 'mina', 'zona_destino' => 'pisco', 'tipo_carga' => 'concentrado'];
    $formulario = fn (array $paradas): array => [...ticketConParadas($this->tracto->id, $paradas), 'carreta_id' => $carreta->id, 'conductor_id' => $conductor->id];

    actingAs(actorConRol('admin'))->post(route('vueltas.store'), $formulario([$concentrado]))->assertSessionHasNoErrors();
    $vuelta = Vuelta::query()->latest('id')->firstOrFail();
    $concentrado['id'] = $vuelta->paradas()->sole()->id;

    actingAs(actorConRol('admin'))->put(route('vueltas.update', $vuelta), $formulario([
        $concentrado,
        ['sentido' => 'ida', 'zona_origen' => 'pisco', 'zona_destino' => 'lima', 'tipo_carga' => 'metalico'],
        ['sentido' => 'regreso', 'zona_origen' => 'lima', 'zona_destino' => 'juliaca', 'tipo_carga' => 'particular', 'cliente' => 'Decora Hogar'],
    ]))->assertSessionHasNoErrors();

    $envio = EnvioWhatsapp::query()->where('alerta', 'carga_programada')->sole();

    expect($envio->numero)->toBe('51950301883')
        ->and($envio->texto)->toBe(implode("\n", [
            "📦 *Carga nueva en el ticket {$vuelta->codigo}*",
            '',
            '🚛 *VEP-897* + carreta BVA-997',
            '👤 Fran Gregorio Vilca Challapa',
            '',
            '• Ida: Pisco → Lima · Metálico',
            '• Vuelta: Lima → Juliaca · Particular · Decora Hogar',
            '',
            'Ver el ticket:',
            route('vueltas.show', $vuelta),
        ]));
});

it('starts the added load alert with the recipients of the programmed ticket alert', function (): void {
    $migracion = require database_path('migrations/2026_12_04_222554_avisa_la_carga_agregada_a_un_ticket.php');

    // Sin «Ticket programado» configurado, vale lo de fábrica.
    $migracion->up();
    expect(ConfiguracionAlerta::para(TipoAlerta::CargaProgramada)->exists)->toBeFalse()
        ->and(ConfiguracionAlerta::para(TipoAlerta::CargaProgramada)->roles)->toBe(['abastecimiento', 'operaciones']);

    $area = AreaAviso::factory()->create();
    ConfiguracionAlerta::factory()->create(['tipo' => TipoAlerta::TicketProgramado, 'por_app' => true, 'por_whatsapp' => true, 'roles' => ['operaciones'], 'usuarios' => [], 'areas' => [$area->id]]);

    $migracion->up();
    $configuracion = ConfiguracionAlerta::para(TipoAlerta::CargaProgramada);

    expect($configuracion->exists)->toBeTrue()
        ->and($configuracion->por_whatsapp)->toBeTrue()
        ->and($configuracion->roles)->toBe(['operaciones'])
        ->and($configuracion->areas)->toBe([$area->id]);

    // Lo que ya se ajustó desde el panel no se pisa.
    $configuracion->update(['por_whatsapp' => false]);
    $migracion->up();

    expect(ConfiguracionAlerta::para(TipoAlerta::CargaProgramada)->por_whatsapp)->toBeFalse();
});

it('moves the notices of the area numbers to the users who own those phones', function (): void {
    $yovani = actorConRol('operaciones');
    $yovani->update(['username' => 'yovanim']);
    $angel = actorConRol('operaciones');
    $angel->update(['celular' => '944203344']);
    $deYovani = AreaAviso::factory()->create(['nombre' => 'Operaciones Melvin', 'numero' => '973282147', 'recibe_recordatorio' => true]);
    $deAngel = AreaAviso::factory()->create(['nombre' => 'Operaciones Angel', 'numero' => '944203344']);
    $deNadie = AreaAviso::factory()->create(['nombre' => 'Grifo', 'numero' => '950301883']);
    $gerente = actorConRol('gerencia');
    $configuracion = ConfiguracionAlerta::factory()->create([
        'tipo' => TipoAlerta::TicketProgramado,
        'por_whatsapp' => true,
        'roles' => ['operaciones'],
        'usuarios' => [$gerente->id],
        'areas' => [$deYovani->id, $deAngel->id, $deNadie->id],
    ]);

    (require database_path('migrations/2026_12_04_230240_pasa_los_avisos_de_las_areas_a_los_usuarios.php'))->up();

    expect($yovani->fresh()->celular)->toBe('973282147')
        ->and($configuracion->fresh()->usuarios)->toBe([$gerente->id, $yovani->id, $angel->id])
        ->and($configuracion->fresh()->areas)->toBe([])
        ->and(AreaAviso::query()->where('activa', true)->orWhere('recibe_recordatorio', true)->count())->toBe(0);
});
