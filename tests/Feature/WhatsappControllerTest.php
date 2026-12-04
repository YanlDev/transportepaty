<?php

use App\Models\Ajuste;
use App\Models\AreaAviso;
use App\Services\ContactoWhatsapp;
use App\Services\WhatsappServicio;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    foreach (['admin', 'visor', 'contador'] as $role) {
        Role::findOrCreate($role, 'web');
    }

    config([
        'transpaty.whatsapp.url' => 'http://whatsapp.test',
        'transpaty.whatsapp.token' => 'token-de-prueba',
    ]);
});

it('keeps everyone but the admin out of the whatsapp screen', function (string $rol): void {
    Http::fake();

    actingAs(actorConRol($rol))->get(route('whatsapp.index'))->assertForbidden();
    actingAs(actorConRol($rol))->post(route('whatsapp.probar'), ['numero' => '987654321'])->assertForbidden();

    Http::assertNothingSent();
})->with(['visor', 'contador']);

it('shows the link state reported by the service', function (): void {
    Http::fake([
        'whatsapp.test/estado' => Http::response(['estado' => 'conectado', 'qr' => null, 'numero' => '51950301881']),
    ]);

    actingAs(actorConRol('admin'))
        ->get(route('whatsapp.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('whatsapp/index')
            ->where('estado.estado', 'conectado')
            ->where('estado.numero', '51950301881')
        );

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer token-de-prueba'));
});

it('reports the service as unavailable instead of failing when it is down', function (): void {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));

    actingAs(actorConRol('admin'))
        ->get(route('whatsapp.index'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->where('estado.estado', 'sin_servicio'));
});

it('sends a test message to the number with the country code added', function (): void {
    Http::fake(['whatsapp.test/enviar' => Http::response(['id' => 'ABC123'])]);

    actingAs(actorConRol('admin'))
        ->post(route('whatsapp.probar'), ['numero' => '987 654 321'])
        ->assertSessionHas('toast.type', 'success');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://whatsapp.test/enviar'
        && $request['numero'] === '51987654321'
        && str_contains($request['texto'], 'Mensaje de prueba'));
});

it('shows the service error when the message cannot be sent', function (): void {
    Http::fake(['whatsapp.test/enviar' => Http::response(['error' => 'El número 51987654321 no tiene WhatsApp.'], 422)]);

    actingAs(actorConRol('admin'))
        ->post(route('whatsapp.probar'), ['numero' => '987654321'])
        ->assertSessionHas('toast', ['type' => 'error', 'message' => 'El número 51987654321 no tiene WhatsApp.']);
});

it('rejects a test number that is not a phone', function (): void {
    Http::fake();

    actingAs(actorConRol('admin'))
        ->post(route('whatsapp.probar'), ['numero' => '123'])
        ->assertSessionHasErrors('numero');

    Http::assertNothingSent();
});

it('asks the service for a pairing code when linking by phone number', function (): void {
    Http::fake(['whatsapp.test/vincular' => Http::response(['codigo' => 'ABCD1234'])]);

    actingAs(actorConRol('admin'))
        ->post(route('whatsapp.vincular'), ['telefono' => '950301881'])
        ->assertSessionHas('codigo_vinculacion', 'ABCD1234');

    Http::assertSent(fn (Request $request): bool => $request['telefono'] === '51950301881');
});

it('lets the admin add, change and remove the areas that get notices', function (): void {
    Http::fake();
    $admin = actorConRol('admin');

    actingAs($admin)
        ->post(route('whatsapp.areas.store'), ['nombre' => 'Centro de Control', 'numero' => '950 301 883'])
        ->assertSessionHasNoErrors();

    $area = AreaAviso::query()->sole();

    expect($area->numero)->toBe('950301883')
        ->and($area->activa)->toBeTrue()
        ->and($area->ve_flete)->toBeFalse();

    actingAs($admin)
        ->put(route('whatsapp.areas.update', $area), ['nombre' => 'Centro de Control', 'numero' => '950301884', 've_flete' => true, 'activa' => false])
        ->assertSessionHasNoErrors();

    expect($area->fresh())
        ->numero->toBe('950301884')
        ->ve_flete->toBeTrue()
        ->activa->toBeFalse();

    actingAs($admin)->delete(route('whatsapp.areas.destroy', $area));

    expect(AreaAviso::query()->count())->toBe(0);
});

it('rejects an area without a valid phone number', function (): void {
    Http::fake();

    actingAs(actorConRol('admin'))
        ->post(route('whatsapp.areas.store'), ['nombre' => 'Centro de Control', 'numero' => '123'])
        ->assertSessionHasErrors('numero');

    expect(AreaAviso::query()->count())->toBe(0);
});

it('keeps everyone but the admin from managing the areas or the oficina phone', function (string $rol): void {
    $area = AreaAviso::factory()->create();

    actingAs(actorConRol($rol))->post(route('whatsapp.areas.store'), ['nombre' => 'X', 'numero' => '950301883'])->assertForbidden();
    actingAs(actorConRol($rol))->put(route('whatsapp.areas.update', $area), ['nombre' => 'X', 'numero' => '950301883'])->assertForbidden();
    actingAs(actorConRol($rol))->delete(route('whatsapp.areas.destroy', $area))->assertForbidden();
    actingAs(actorConRol($rol))->put(route('whatsapp.oficina'), ['telefono_oficina' => '1'])->assertForbidden();
})->with(['visor', 'contador']);

it('saves the oficina phone', function (): void {
    Http::fake();

    actingAs(actorConRol('admin'))
        ->put(route('whatsapp.oficina'), ['telefono_oficina' => ' 923-275-353 '])
        ->assertSessionHasNoErrors();

    expect(Ajuste::valor(Ajuste::TELEFONO_OFICINA))->toBe('923-275-353')
        ->and(app(ContactoWhatsapp::class)->telefonoOficina())->toBe('923-275-353');
});

it('remembers for a few seconds whether the number is linked, instead of asking on every page load', function (): void {
    Http::fake(['whatsapp.test/estado' => Http::response(['estado' => 'conectado', 'qr' => null, 'numero' => '51950301881'])]);

    $whatsapp = app(WhatsappServicio::class);

    expect($whatsapp->conectado())->toBeTrue()
        ->and($whatsapp->conectado())->toBeTrue();

    Http::assertSentCount(1);
});

it('treats a service that does not answer as not linked', function (): void {
    Http::fake(fn () => throw new ConnectionException('Operation timed out after 2000 milliseconds'));

    expect(app(WhatsappServicio::class)->conectado())->toBeFalse();
});

it('saves the reminder hour and which areas get it', function (): void {
    Http::fake();
    $admin = actorConRol('admin');
    $area = AreaAviso::factory()->create();

    actingAs($admin)->put(route('whatsapp.recordatorio'), ['hora' => '10:30'])->assertSessionHasNoErrors();
    actingAs($admin)->put(route('whatsapp.recordatorio'), ['hora' => '25:00'])->assertSessionHasErrors('hora');
    actingAs($admin)->put(route('whatsapp.areas.update', $area), [
        'nombre' => $area->nombre, 'numero' => $area->numero, 'recibe_recordatorio' => true,
    ])->assertSessionHasNoErrors();

    expect(Ajuste::valor(Ajuste::HORA_RECORDATORIO))->toBe('10:30')
        ->and($area->fresh()->recibe_recordatorio)->toBeTrue();

    actingAs($admin)->put(route('whatsapp.recordatorio'), ['hora' => null]);

    expect(Ajuste::valor(Ajuste::HORA_RECORDATORIO))->toBeNull();
});

it('lists the users with their phone and lets the admin load or fix it from there', function (): void {
    Http::fake();
    $admin = actorConRol('admin');
    $admin->update(['name' => 'Admin Transpaty']);
    $alfredo = actorConRol('contador');
    $alfredo->update(['name' => 'Alfredo Rosello', 'username' => 'arrosello']);
    $deBaja = actorConRol('visor');
    $deBaja->forceFill(['baja_at' => now()])->save();

    actingAs($admin)
        ->get(route('whatsapp.index'))
        ->assertInertia(fn (Assert $page) => $page
            // Los que ya no están en la empresa no aparecen.
            ->has('usuarios', 2)
            ->where('usuarios.1', ['id' => $alfredo->id, 'nombre' => 'Alfredo Rosello', 'usuario' => 'arrosello', 'roles' => ['contador'], 'celular' => null]));

    actingAs($admin)
        ->put(route('whatsapp.usuarios.celular', $alfredo), ['celular' => '987 654 321'])
        ->assertSessionHasNoErrors();

    expect($alfredo->fresh()->celular)->toBe('987654321');

    // Vacío lo quita.
    actingAs($admin)->put(route('whatsapp.usuarios.celular', $alfredo), ['celular' => ''])->assertSessionHasNoErrors();

    expect($alfredo->fresh()->celular)->toBeNull();
});

it('rejects a user phone that is not a phone, and keeps the others from changing it', function (): void {
    Http::fake();
    $usuario = actorConRol('visor');

    actingAs(actorConRol('admin'))
        ->put(route('whatsapp.usuarios.celular', $usuario), ['celular' => '123'])
        ->assertSessionHasErrors('celular');

    actingAs(actorConRol('contador'))
        ->put(route('whatsapp.usuarios.celular', $usuario), ['celular' => '987654321'])
        ->assertForbidden();

    expect($usuario->fresh()->celular)->toBeNull();
});
