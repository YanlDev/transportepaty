<?php

use App\Enums\SentidoTramo;
use App\Enums\TipoCarga;
use App\Enums\TipoVehiculo;
use App\Enums\ZonaRuta;
use App\Models\Factura;
use App\Models\ParadaVuelta;
use App\Models\Ruta;
use App\Models\RutaVuelta;
use App\Models\Vehiculo;
use App\Models\Viaje;
use App\Models\Vuelta;
use App\Services\RetornosVacios;

use function Pest\Laravel\actingAs;

/** El ticket que bajó con concentrado a Pisco y todavía no tiene vuelta. */
function ticketLiberadoEnPisco(string $placa): Vuelta
{
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto, 'placa' => $placa]);
    $ticket = Vuelta::factory()->programada()->create(['tracto_id' => $tracto->id, 'inicio' => now()->subDays(6)->toDateString()]);
    RutaVuelta::factory()->create(['vuelta_id' => $ticket->id]);
    ParadaVuelta::factory()->create([
        'vuelta_id' => $ticket->id, 'sentido' => SentidoTramo::Ida, 'orden' => 1,
        'zona_origen' => ZonaRuta::Mina, 'zona_destino' => ZonaRuta::Pisco, 'tipo_carga' => TipoCarga::Concentrado,
    ]);

    return $ticket;
}

/**
 * La unidad descarga en Pisco y la liberan sin carga: Programación lo marca
 * en el ticket y el regreso queda en morado, con su combustible, esperando
 * la guía que va a cargar.
 */
it('marca «Regresa vacía» desde el panel del ticket', function (): void {
    $ticket = ticketLiberadoEnPisco('RVA-010');

    actingAs(actorConRol('admin'));

    visit('/vueltas')
        ->on()->desktop()
        ->click('RVA010')
        ->click('button:has-text("Regresa vacía")')
        ->click('#regresa-vacia [role="combobox"]')
        ->click('[role="option"]:has-text("Retorno vacío a mina")')
        ->type('#regresa-vacia textarea', 'Liberación Pisco')
        ->click('Anotar retorno vacío')
        ->assertSee('Esperando su guía')
        ->assertSee('+65 gal')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: true, filename: 'retorno-vacio-ticket');

    expect($ticket->fresh()->topeDe(SentidoTramo::Regreso))->toBe(65.0)
        ->and($ticket->retornosVacios()->count())->toBe(1);
});

/**
 * Facturación ve los retornos vacíos en su propia lista, con la guía de la
 * que cuelga cada uno, y los pone juntos en una factura.
 */
it('pone el retorno vacío en su factura desde la lista de facturación', function (): void {
    $ticket = ticketLiberadoEnPisco('RVA-020');
    $retorno = app(RetornosVacios::class)->registrar($ticket, Ruta::query()->where('nombre', 'Retorno vacío a mina')->sole(), now()->subDays(3));
    Viaje::factory()->tipoCarga(TipoCarga::Concentrado)->create([
        'numero_gr' => 'EG03-00077001', 'tracto_id' => $ticket->tracto_id,
        'origen' => 'CAR. DESVIO C.JULIACA-MACUSANI KM. 102 - ANTAUTA - MELGAR - PUNO',
        'destino' => 'CAR. PANAMERICANA SUR KM. 238 - PARACAS - PISCO - ICA',
        'fecha_traslado' => now()->subDay()->toDateString(), 'fecha_emision' => now()->subDay()->toDateString(),
    ]);
    $factura = Factura::factory()->create(['numero' => 'E001-15001', 'fecha_emision' => now()->toDateString()]);

    actingAs(actorConRol('admin'));

    // La guía de la que cuelga va en morado en Guías y en la cobranza.
    visit('/viajes')
        ->on()->desktop()
        ->assertSee('EG03-00077001')
        ->assertSee('Retorno vacío')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: true, filename: 'retorno-vacio-guias');

    visit('/contabilidad')
        ->on()->desktop()
        ->assertSee('EG03-00077001')
        ->assertSee('Retorno vacío')
        ->assertSee('por facturar')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: true, filename: 'retorno-vacio-cobranza');

    visit('/contabilidad/retornos-vacios')
        ->on()->desktop()
        ->assertSee('Pisco → Mina San Rafael')
        ->assertSee('EG03-00077001')
        ->click('table button[role="checkbox"] >> nth=1')
        ->click('button:has-text("Poner en factura")')
        ->type('[role="dialog"] input', 'E001-15001')
        ->click('Poner en la factura')
        ->assertSee('1 retorno vacío puesto en la factura E001-15001')
        ->assertSee('Sacar de la factura')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: true, filename: 'retorno-vacio-facturacion');

    expect($retorno->fresh()->factura_id)->toBe($factura->id);
});
