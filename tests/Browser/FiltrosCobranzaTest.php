<?php

use App\Enums\Moneda;
use App\Enums\TipoCarga;
use App\Models\Factura;
use App\Models\Viaje;
use Carbon\CarbonImmutable;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    Role::findOrCreate('admin', 'web');
    config(['transpaty.facturacion.inicio_cobranza' => '2026-01-01']);
});

/**
 * Tres viajes del mes pasado —al inicio, a la mitad y al final— para que un
 * rango marcado en el calendario deje adentro solo el del medio.
 *
 * @return array{0: CarbonImmutable, 1: CarbonImmutable}
 */
function viajesDelMesPasado(): array
{
    $mes = CarbonImmutable::now()->subMonthNoOverflow()->startOfMonth();

    Viaje::factory()->create(['numero_gr' => 'EG03-INICIO', 'fecha_traslado' => $mes->addDays(1)->toDateString()]);
    Viaje::factory()->create(['numero_gr' => 'EG03-MEDIO', 'fecha_traslado' => $mes->addDays(11)->toDateString()]);
    Viaje::factory()->create(['numero_gr' => 'EG03-FINAL', 'fecha_traslado' => $mes->addDays(24)->toDateString()]);

    return [$mes->addDays(9), $mes->addDays(14)];
}

/**
 * Las fechas se eligen como en una web de vuelos: se abre el calendario, se
 * marca el primer día y después el último, y recién ahí se filtra.
 */
it('filtra la cobranza por un rango marcado en el calendario', function (): void {
    actingAs(actorConRol('admin'));
    [$desde, $hasta] = viajesDelMesPasado();

    visit('/contabilidad')
        ->on()->desktop()
        ->click('[aria-label="Fechas"]')
        ->assertSee('Marca el primer día del rango.')
        ->click('[data-dia="'.$desde->toDateString().'"]')
        ->assertSee('Ahora marca el último día.')
        ->hover('[data-dia="'.$hasta->toDateString().'"]')
        ->screenshot(filename: 'cobranza-calendario-escritorio')
        ->click('[data-dia="'.$hasta->toDateString().'"]')
        ->assertQueryStringHas('desde', $desde->toDateString())
        ->assertQueryStringHas('hasta', $hasta->toDateString())
        ->assertQueryStringMissing('mes')
        ->assertSee('EG03-MEDIO')
        ->assertDontSee('EG03-INICIO')
        ->assertDontSee('EG03-FINAL')
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'cobranza-rango-puesto');
});

/**
 * En el celular los filtros viven en su panel y entra un solo mes, que se
 * abre en el actual: un paso atrás y se marca igual.
 */
it('marca el rango también desde el celular', function (): void {
    actingAs(actorConRol('admin'));
    [$desde, $hasta] = viajesDelMesPasado();

    visit('/contabilidad')
        ->on()->mobile()
        ->click('[aria-label="Filtros"]')
        ->click('[aria-label="Fechas"]')
        ->click('[aria-label="Mes anterior"]')
        ->click('[data-dia="'.$desde->toDateString().'"]')
        ->screenshot(filename: 'cobranza-calendario-celular')
        ->click('[data-dia="'.$hasta->toDateString().'"]')
        ->assertQueryStringHas('desde', $desde->toDateString())
        ->assertQueryStringHas('hasta', $hasta->toDateString())
        ->click('Ver resultados')
        ->assertSee('EG03-MEDIO')
        ->assertDontSee('EG03-INICIO')
        ->assertNoJavaScriptErrors();
});

it('marca el rango aunque se elija primero el último día', function (): void {
    actingAs(actorConRol('admin'));
    [$desde, $hasta] = viajesDelMesPasado();

    visit('/contabilidad')
        ->on()->desktop()
        ->click('[aria-label="Fechas"]')
        ->click('[data-dia="'.$hasta->toDateString().'"]')
        ->click('[data-dia="'.$desde->toDateString().'"]')
        ->assertQueryStringHas('desde', $desde->toDateString())
        ->assertQueryStringHas('hasta', $hasta->toDateString())
        ->assertSee('EG03-MEDIO')
        ->assertNoJavaScriptErrors();
});

/**
 * El mes entero es un atajo del mismo calendario, y quitar las fechas vuelve
 * a mostrar todo.
 */
it('filtra por un mes completo desde los atajos y lo quita', function (): void {
    actingAs(actorConRol('admin'));
    viajesDelMesPasado();
    Viaje::factory()->create(['numero_gr' => 'EG03-DEHOY', 'fecha_traslado' => now()->toDateString()]);

    $mes = CarbonImmutable::now()->subMonthNoOverflow()->format('Y-m');

    visit('/contabilidad')
        ->on()->desktop()
        ->click('[aria-label="Fechas"]')
        ->click('[aria-label="Atajos de fecha"] button:nth-of-type(5)')
        ->assertQueryStringHas('mes', $mes)
        ->assertQueryStringMissing('desde')
        ->assertSee('EG03-MEDIO')
        ->assertDontSee('EG03-DEHOY')
        ->click('[aria-label^="Fechas: "]')
        ->click('Quitar fechas')
        ->assertQueryStringMissing('mes')
        ->assertSee('EG03-DEHOY')
        ->assertNoJavaScriptErrors();
});

it('filtra la cobranza por tipo de carga y busca por placa', function (): void {
    actingAs(actorConRol('admin'));
    $concentrado = Viaje::factory()->tipoCarga(TipoCarga::Concentrado)->create([
        'numero_gr' => 'EG03-CONCENTRADO', 'placa_tracto' => 'TCK922', 'conductor_nombre' => 'ROMERO SANCHEZ ADRIAN OSVINO',
    ]);
    Viaje::factory()->tipoCarga(TipoCarga::Metalico)->create([
        'numero_gr' => 'EG03-METALICO', 'placa_tracto' => 'VEP793', 'conductor_nombre' => 'MAMANI CLEMENCIA ROSENDO',
    ]);
    Factura::factory()->create(['monto' => 11800, 'fecha_emision' => now()->subDays(5)])->viajes()->attach($concentrado);
    Factura::factory()->create(['monto' => 2633.26, 'moneda' => Moneda::Dolares, 'fecha_emision' => now()->subDays(3)])->viajes()->attach($concentrado);

    visit('/contabilidad')
        ->on()->desktop()
        ->screenshot(fullPage: true, filename: 'cobranza-ordenada')
        ->click('[aria-label="Carga"]')
        ->click('[role="option"]:has-text("Metálico")')
        ->assertQueryStringHas('tipo_carga', 'metalico')
        ->assertSee('EG03-METALICO')
        ->assertDontSee('EG03-CONCENTRADO')
        ->click('Limpiar')
        ->assertSee('EG03-CONCENTRADO')
        ->type('[aria-label="Buscar en la cobranza"]', 'adrian romero')
        ->assertQueryStringHas('buscar', 'adrian romero')
        ->assertSee('EG03-CONCENTRADO')
        ->assertDontSee('EG03-METALICO')
        ->assertNoJavaScriptErrors();
});
