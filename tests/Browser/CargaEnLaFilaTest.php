<?php

use App\Enums\EstadoVuelta;
use App\Enums\SentidoTramo;
use App\Enums\TipoVehiculo;
use App\Models\Abastecimiento;
use App\Models\PuntoAbastecimiento;
use App\Models\RevisionTaller;
use App\Models\RutaVuelta;
use App\Models\Vehiculo;
use App\Models\Vuelta;

use function Pest\Laravel\actingAs;

/**
 * Un ticket con la ruta a Pisco (tope 220) y, detrás, un viaje ya cerrado
 * de esa misma ruta que cargó 150 en la mina y 70 en Arequipa: eso es lo
 * que el formulario de la fila deja propuesto.
 */
function ticketConCostumbre(string $placa): Vuelta
{
    $ruta = rutaDelCatalogo('Concentrado a Pisco')->load(['lineas.punto', 'variantes']);
    $conLaRuta = function (string $placa, array $atributos = []) use ($ruta): Vuelta {
        $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto, 'placa' => $placa]);
        $vuelta = Vuelta::factory()->create(['tracto_id' => $tracto->id, 'inicio' => now()->subDay()->toDateString(), ...$atributos]);
        RevisionTaller::factory()->create(['vuelta_id' => $vuelta->id]);
        $vuelta->rutas()->create([...RutaVuelta::copiaDe($ruta, null), 'sentido' => SentidoTramo::Ida, 'orden' => 1]);

        return $vuelta;
    };

    $anterior = $conLaRuta('ANT-001', ['inicio' => now()->subDays(9)->toDateString()]);
    $mina = PuntoAbastecimiento::query()->where('nombre', 'Mina')->sole();
    $arequipa = PuntoAbastecimiento::query()->where('nombre', 'Arequipa')->sole();
    Abastecimiento::factory()->paraVuelta($anterior)->create(['punto_abastecimiento_id' => $mina->id, 'galones' => 150, 'precio_autorizado' => 16.4, 'fecha' => now()->subDays(8)->toDateString()]);
    Abastecimiento::factory()->paraVuelta($anterior)->create(['punto_abastecimiento_id' => $arequipa->id, 'galones' => 70, 'precio_autorizado' => 15.9, 'fecha' => now()->subDays(6)->toDateString()]);
    $anterior->update(['estado' => EstadoVuelta::Cerrada]);

    return $conLaRuta($placa);
}

/**
 * La carga se registra en la misma fila del ticket, en un paso y con todo
 * propuesto: el grifo y los galones que se suelen cargar en esa ruta, el
 * último precio de ese grifo y la fecha de hoy. Guardar deja lista la
 * siguiente (el otro grifo, lo que falta) y al completar el tope se cierra.
 */
it('registra las cargas de un ticket desde su fila, con el grifo y los galones propuestos', function (): void {
    $vuelta = ticketConCostumbre('CRG-150');

    actingAs(actorConRol('admin'));

    $pagina = visit('/abastecimiento')
        ->on()->desktop()
        ->assertSee('CRG150')
        ->click('table button:has-text("Cargar")')
        ->assertSee('quedan 220 gal del tope de 220 gal')
        ->assertValue('table input[name="galones"]', '150')
        ->assertValue('table input[name="precio_galon"]', '16.4')
        ->screenshot(fullPage: true, filename: 'carga-en-la-fila')
        ->click('table form button[type="submit"]')
        ->assertSee('Combustible registrado')
        ->assertSee('quedan 70 gal del tope de 220 gal')
        ->assertValue('table input[name="galones"]', '70')
        ->assertValue('table input[name="precio_galon"]', '15.9')
        ->click('table form button[type="submit"]')
        ->assertDontSee('quedan 70 gal')
        ->assertSee('Completo')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: true, filename: 'carga-en-la-fila-completo');

    $cargas = $vuelta->abastecimientos()->vigentes()->with('punto')->orderBy('id')->get();

    expect($cargas)->toHaveCount(2)
        ->and($cargas->map(fn (Abastecimiento $carga): array => [$carga->punto->nombre, (float) $carga->galones, (float) $carga->precio_autorizado])->all())
        ->toBe([['Mina', 150.0, 16.4], ['Arequipa', 70.0, 15.9]])
        ->and($vuelta->fresh()->topeDe(SentidoTramo::Ida))->toBe(220.0);
});

it('registra la carga desde la tarjeta del ticket en el celular', function (): void {
    $vuelta = ticketConCostumbre('CEL-150');

    actingAs(actorConRol('admin'));

    visit('/abastecimiento')
        ->on()->mobile()
        ->assertSee('CEL150')
        ->click('article button:has-text("Cargar")')
        ->assertValue('article input[name="galones"]', '150')
        ->screenshot(fullPage: true, filename: 'carga-en-la-fila-celular')
        ->click('article form button[type="submit"]')
        ->assertSee('Combustible registrado')
        ->assertNoJavaScriptErrors();

    expect((float) $vuelta->abastecimientos()->vigentes()->sum('galones'))->toBe(150.0);
});
