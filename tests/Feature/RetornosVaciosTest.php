<?php

use App\Enums\SentidoTramo;
use App\Enums\TipoCarga;
use App\Enums\ZonaRuta;
use App\Models\Factura;
use App\Models\ParadaVuelta;
use App\Models\RetornoVacio;
use App\Models\Ruta;
use App\Models\RutaVuelta;
use App\Models\Viaje;
use App\Models\Vuelta;
use App\Services\AsignadorVueltas;
use App\Services\OpcionesDeTramo;
use App\Services\ResumenCobranza;
use App\Services\RetornosVacios;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

const DIRECCION_MINA = 'CAR. DESVIO C.JULIACA-MACUSANI KM. 102 - ANTAUTA - MELGAR - PUNO';
const DIRECCION_PISCO = 'CAR. PANAMERICANA SUR KM. 238 - PARACAS - PISCO - ICA';
const DIRECCION_CALLAO = 'CALLE JUAN MILLER NRO. 176 - CALLAO - CALLAO';

beforeEach(function (): void {
    foreach (['admin', 'visor', 'contador'] as $rol) {
        Role::findOrCreate($rol, 'web');
    }

    $this->aMina = Ruta::query()->where('nombre', 'Retorno vacío a mina')->sole();
    $this->delCallao = Ruta::query()->where('nombre', 'Retorno vacío Callao – Pisco')->sole();

    // El ticket que bajó con concentrado a Pisco: 220 gal en la ida.
    $this->ticket = Vuelta::factory()->programada()->create(['inicio' => now()->subDays(6)->toDateString()]);
    RutaVuelta::factory()->create(['vuelta_id' => $this->ticket->id]);
    ParadaVuelta::factory()->create([
        'vuelta_id' => $this->ticket->id, 'sentido' => SentidoTramo::Ida, 'orden' => 1,
        'zona_origen' => ZonaRuta::Mina, 'zona_destino' => ZonaRuta::Pisco, 'tipo_carga' => TipoCarga::Concentrado,
    ]);
});

/** Una GR de la unidad del ticket. */
function guiaDeLaUnidad(Vuelta $ticket, string $origen, string $destino, string $fecha, TipoCarga $carga = TipoCarga::Concentrado): Viaje
{
    return Viaje::factory()->tipoCarga($carga)->create([
        'tracto_id' => $ticket->tracto_id, 'origen' => $origen, 'destino' => $destino, 'fecha_traslado' => $fecha, 'fecha_emision' => $fecha,
    ]);
}

it('marks the empty return on the ticket: the stop, its gallons and a charge waiting for its GR', function (): void {
    $liberada = now()->subDays(2)->toDateString();

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.retornos-vacios.store', $this->ticket), ['ruta_id' => $this->aMina->id, 'fecha' => $liberada, 'nota' => 'Liberada sin escoria'])
        ->assertSessionHasNoErrors();

    $retorno = RetornoVacio::query()->sole();
    $vacia = $this->ticket->paradas()->where('sentido', SentidoTramo::Regreso)->sole();

    expect($this->ticket->fresh()->topeDe(SentidoTramo::Regreso))->toBe(65.0)
        ->and($this->ticket->fresh()->topeDe(SentidoTramo::Ida))->toBe(220.0)
        ->and($vacia->tipo_carga)->toBe(TipoCarga::Vacio)
        ->and($vacia->zona_origen)->toBe(ZonaRuta::Pisco)
        ->and($vacia->zona_destino)->toBe(ZonaRuta::Mina)
        ->and($retorno->paradas_creadas)->toBe([$vacia->id])
        ->and($retorno->fecha->toDateString())->toBe($liberada)
        ->and($retorno->estaColgado())->toBeFalse()
        ->and($retorno->tracto_id)->toBe($this->ticket->tracto_id);

    actingAs(actorConRol('admin'))
        ->get(route('vueltas.show', $this->ticket))
        ->assertInertia(fn (Assert $page) => $page
            ->where('ticket.adicionales.0.galones', 65)
            ->where('ticket.adicionales.0.retorno_vacio.trayecto', 'Pisco → Mina San Rafael')
            ->where('ticket.adicionales.0.retorno_vacio.guia', null)
            ->where('ticket.paradas_de_retorno_vacio', [$vacia->id])
            ->has('ticket.opciones_retorno_vacio', 2));
});

it('is marked only by whoever programs', function (): void {
    actingAs(actorConRol('abastecimiento'))
        ->post(route('vueltas.retornos-vacios.store', $this->ticket), ['ruta_id' => $this->aMina->id, 'fecha' => now()->toDateString()])
        ->assertForbidden();

    // Una ruta cualquiera no es un retorno vacío, y la fecha no puede ser futura.
    actingAs(actorConRol('admin'))
        ->post(route('vueltas.retornos-vacios.store', $this->ticket), ['ruta_id' => Ruta::factory()->create()->id, 'fecha' => now()->addDay()->toDateString()])
        ->assertSessionHasErrors(['ruta_id', 'fecha']);

    expect(RetornoVacio::query()->count())->toBe(0);
});

it('hangs the empty return on the next GR of the unit that leaves from where it went to load', function (): void {
    $retorno = app(RetornosVacios::class)->registrar($this->ticket, $this->aMina, now()->subDays(3));

    // No es de la mina, es de otra unidad o es anterior a la liberación: no cuentan.
    guiaDeLaUnidad($this->ticket, DIRECCION_PISCO, DIRECCION_CALLAO, now()->subDays(2)->toDateString(), TipoCarga::Metalico);
    Viaje::factory()->create(['origen' => DIRECCION_MINA, 'fecha_traslado' => now()->subDay()->toDateString()]);
    guiaDeLaUnidad($this->ticket, DIRECCION_MINA, DIRECCION_PISCO, now()->subDays(5)->toDateString());

    expect($retorno->fresh()->estaColgado())->toBeFalse();

    $concentrado = guiaDeLaUnidad($this->ticket, DIRECCION_MINA, DIRECCION_PISCO, now()->toDateString());
    $otro = guiaDeLaUnidad($this->ticket, DIRECCION_MINA, DIRECCION_PISCO, now()->toDateString());

    expect($retorno->fresh()->viaje_id)->toBe($concentrado->id)
        ->and($concentrado->retornoVacio->is($retorno))->toBeTrue()
        ->and($otro->retornoVacio)->toBeNull();
});

it('hangs it right away when the GR is already in the system', function (): void {
    $anterior = guiaDeLaUnidad($this->ticket, DIRECCION_MINA, DIRECCION_PISCO, now()->subDays(6)->toDateString());
    $siguiente = guiaDeLaUnidad($this->ticket, DIRECCION_MINA, DIRECCION_PISCO, now()->subDay()->toDateString());

    $retorno = app(RetornosVacios::class)->registrar($this->ticket, $this->aMina, now()->subDays(3));

    expect($retorno->viaje_id)->toBe($siguiente->id)
        ->and($anterior->retornoVacio)->toBeNull();
});

it('adds 50 gallons and a second metal stop when it comes back empty from Callao to Pisco', function (): void {
    $primerMetalico = ParadaVuelta::factory()->create([
        'vuelta_id' => $this->ticket->id, 'sentido' => SentidoTramo::Ida, 'orden' => 2,
        'zona_origen' => ZonaRuta::Pisco, 'zona_destino' => ZonaRuta::Lima, 'tipo_carga' => TipoCarga::Metalico,
    ]);
    guiaDeLaUnidad($this->ticket, DIRECCION_PISCO, DIRECCION_CALLAO, now()->subDays(3)->toDateString(), TipoCarga::Metalico)
        ->forceFill(['parada_vuelta_id' => $primerMetalico->id])->save();

    $retorno = app(RetornosVacios::class)->registrar($this->ticket, $this->delCallao, now()->subDays(2));

    $ida = $this->ticket->paradas()->where('sentido', SentidoTramo::Ida)->orderBy('orden')->get();

    expect($this->ticket->fresh()->topeDe(SentidoTramo::Ida))->toBe(270.0)
        ->and($ida->map(fn (ParadaVuelta $parada): string => $parada->tipo_carga->value)->all())->toBe(['concentrado', 'metalico', 'vacio', 'metalico'])
        ->and($retorno->zona_destino)->toBe(ZonaRuta::Pisco)
        ->and($retorno->trayecto())->toBe('Callao → Pisco')
        ->and($retorno->estaColgado())->toBeFalse();

    // El segundo metálico va a la parada que todavía no tiene GR, y el vacío cuelga de él.
    $segundo = guiaDeLaUnidad($this->ticket, DIRECCION_PISCO, DIRECCION_CALLAO, now()->toDateString(), TipoCarga::Metalico);
    $asignador = app(AsignadorVueltas::class);
    $sugerencia = $asignador->sugerencia($segundo, $asignador->ticketsPara($segundo));

    expect($sugerencia['parada_id'])->toBe($ida->last()->id)
        ->and($retorno->fresh()->viaje_id)->toBe($segundo->id);
});

it('does not offer the empty return routes when programming or as a plain extra', function (): void {
    $opciones = app(OpcionesDeTramo::class)->todas();
    $nombres = collect([...$opciones['ida'], ...$opciones['regreso']])->pluck('label');

    expect($nombres)->not->toContain('Retorno vacío a mina')
        ->and($nombres)->not->toContain('Retorno vacío Callao – Pisco');

    actingAs(actorConRol('admin'))
        ->post(route('vueltas.adicionales.store', $this->ticket), ['sentido' => 'regreso', 'ruta_id' => $this->aMina->id, 'motivo' => 'Regresa vacía'])
        ->assertSessionHasErrors('ruta_id');
});

it('removes the empty return from the ticket while it is not invoiced', function (): void {
    $retorno = app(RetornosVacios::class)->registrar($this->ticket, $this->aMina, now()->subDays(2));

    // Quitar su adicional quita el retorno entero.
    actingAs(actorConRol('admin'))
        ->delete(route('vueltas.adicionales.destroy', [$this->ticket, $retorno->ruta_vuelta_id]))
        ->assertSessionHasNoErrors();

    expect(RetornoVacio::query()->count())->toBe(0)
        ->and($this->ticket->paradas()->where('sentido', SentidoTramo::Regreso)->count())->toBe(0)
        ->and($this->ticket->fresh()->topeDe(SentidoTramo::Regreso))->toBeNull();

    $facturado = app(RetornosVacios::class)->registrar($this->ticket, $this->aMina, now()->subDays(2));
    $facturado->update(['factura_id' => Factura::factory()->create()->id]);

    actingAs(actorConRol('admin'))
        ->delete(route('vueltas.retornos-vacios.destroy', [$this->ticket, $facturado]))
        ->assertSessionHasErrors('retorno');

    expect($facturado->fresh())->not->toBeNull();
});

it('invoices several empty returns together, apart from the freight of their GRs', function (): void {
    $otroTicket = Vuelta::factory()->programada()->create(['inicio' => now()->subDays(6)->toDateString()]);
    $servicio = app(RetornosVacios::class);
    $uno = $servicio->registrar($this->ticket, $this->aMina, now()->subDays(3));
    $dos = $servicio->registrar($otroTicket, $this->aMina, now()->subDays(3));
    $esperando = $servicio->registrar(Vuelta::factory()->programada()->create(['inicio' => now()->subDays(6)->toDateString()]), $this->aMina, now()->subDays(3));

    $guiaUno = guiaDeLaUnidad($this->ticket, DIRECCION_MINA, DIRECCION_PISCO, now()->subDay()->toDateString());
    $guiaDos = guiaDeLaUnidad($otroTicket, DIRECCION_MINA, DIRECCION_PISCO, now()->subDay()->toDateString());
    $factura = Factura::factory()->create(['numero' => 'E001-15001', 'fecha_emision' => now()->toDateString()]);

    // Sin la factura registrada, o con uno que todavía espera su guía, no se puede.
    actingAs(actorConRol('admin'))
        ->post(route('retornos-vacios.facturar'), ['retorno_ids' => [$uno->id], 'numero_factura' => 'E001-99999'])
        ->assertSessionHasErrors('numero_factura');
    actingAs(actorConRol('admin'))
        ->post(route('retornos-vacios.facturar'), ['retorno_ids' => [$uno->id, $esperando->id], 'numero_factura' => 'E001-15001'])
        ->assertSessionHasErrors('retornos');

    actingAs(actorConRol('admin'))
        ->post(route('retornos-vacios.facturar'), ['retorno_ids' => [$uno->id, $dos->id], 'numero_factura' => 'e001-15001'])
        ->assertSessionHasNoErrors();

    expect($factura->retornosVacios()->count())->toBe(2)
        // El flete de esas GR sigue por facturar: la factura del vacío no las toca.
        ->and($guiaUno->facturas()->count())->toBe(0)
        ->and($guiaDos->facturas()->count())->toBe(0);

    // Entra a los totales de la cobranza por las GR de las que cuelgan sus retornos.
    $partes = app(ResumenCobranza::class)->partes(['buscar' => null, 'cliente' => null, 'estado' => null, 'tipo_carga' => null, 'mes' => null, 'desde' => null, 'hasta' => null]);

    expect($partes->map(fn ($parte) => $parte->factura->numero)->all())->toBe(['E001-15001']);

    // No queda en «Facturas por asociar», y las GR se ven marcadas.
    actingAs(actorConRol('admin'))
        ->get(route('contabilidad.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('facturasPorAsociar', [])
            ->where('viajes.data.0.retorno_vacio.factura', 'E001-15001'));

    actingAs(actorConRol('admin'))
        ->get(route('retornos-vacios.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('contabilidad/retornos-vacios')
            ->has('retornos', 3)
            ->where('puede_facturar', true));

    actingAs(actorConRol('admin'))
        ->delete(route('retornos-vacios.sacar', $uno))
        ->assertSessionHasNoErrors();

    expect($uno->fresh()->factura_id)->toBeNull()
        ->and($dos->fresh()->factura_id)->toBe($factura->id);
});

it('registers a past empty return from the console, also on a closed ticket', function (): void {
    $this->ticket->update(['llegada_el' => now()->subDay()->toDateString(), 'llegada_deducida' => true]);
    $siguiente = guiaDeLaUnidad($this->ticket, DIRECCION_MINA, DIRECCION_PISCO, now()->toDateString());
    $placa = $this->ticket->tracto->placa;

    $this->artisan('transpaty:retorno-vacio', ['placa' => $placa, 'fecha' => now()->subDays(2)->format('d/m/Y')])->assertSuccessful();
    // Otra vez no lo repite.
    $this->artisan('transpaty:retorno-vacio', ['placa' => $placa, 'fecha' => now()->subDays(2)->format('d/m/Y')])->assertSuccessful();

    $retorno = RetornoVacio::query()->sole();

    expect($retorno->vuelta_id)->toBe($this->ticket->id)
        ->and($retorno->viaje_id)->toBe($siguiente->id)
        ->and($this->ticket->fresh()->topeDe(SentidoTramo::Regreso))->toBe(65.0);

    $this->artisan('transpaty:retorno-vacio', ['placa' => 'ZZZ-000', 'fecha' => '2026-11-28'])->assertFailed();
});

it('still registers and hangs the return when the catalog renamed it and sends it to Juliaca', function (): void {
    $this->aMina->update([
        'nombre' => 'Retorno Pisco - Juliaca (Vacio)',
        'paradas' => [['zona_origen' => 'pisco', 'zona_destino' => 'juliaca', 'tipo_carga' => 'vacio']],
    ]);
    $siguiente = guiaDeLaUnidad($this->ticket, DIRECCION_MINA, DIRECCION_PISCO, now()->toDateString());

    $this->artisan('transpaty:retorno-vacio', ['placa' => $this->ticket->tracto->placa, 'fecha' => now()->subDays(2)->format('d/m/Y')])->assertSuccessful();

    $retorno = RetornoVacio::query()->sole();

    expect($retorno->zona_destino)->toBe(ZonaRuta::Juliaca)
        ->and($retorno->rutaVuelta->ruta_id)->toBe($this->aMina->id)
        ->and($retorno->viaje_id)->toBe($siguiente->id);
});

it('hangs a return to Juliaca on the next GR that leaves the mine when it arrives later', function (): void {
    $this->aMina->update(['paradas' => [['zona_origen' => 'pisco', 'zona_destino' => 'juliaca', 'tipo_carga' => 'vacio']]]);
    $retorno = app(RetornosVacios::class)->registrar($this->ticket, $this->aMina, now()->subDays(2));

    expect($retorno->estaColgado())->toBeFalse();

    $concentrado = guiaDeLaUnidad($this->ticket, DIRECCION_MINA, DIRECCION_PISCO, now()->toDateString());

    expect($retorno->fresh()->viaje_id)->toBe($concentrado->id);
});
