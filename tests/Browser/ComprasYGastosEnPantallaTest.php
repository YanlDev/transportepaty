<?php

use App\Enums\AreaGasto;
use App\Enums\EstadoValeCompra;
use App\Enums\Moneda;
use App\Enums\TipoVehiculo;
use App\Models\Articulo;
use App\Models\PagoCompra;
use App\Models\Proveedor;
use App\Models\ValeCompra;
use App\Models\ValeGasto;
use App\Models\Vehiculo;

use function Pest\Laravel\actingAs;

/**
 * Gerencia abre el registro, ve juntos los pedidos de compra y los vales de
 * gasto con lo que se debe, y desde el proveedor llega a su ficha.
 */
it('muestra el registro de compras y gastos y lleva a la ficha del proveedor', function (): void {
    $proveedor = Proveedor::factory()->create(['razon_social' => 'Multi-Repuestos Diesel S.R.L.', 'nombre_comercial' => null, 'ruc' => '20455555551']);
    $llanta = Articulo::factory()->create(['nombre' => 'LLANTA 295/80 R22.5']);

    $vencido = ValeCompra::factory()->for($proveedor)->create([
        'estado' => EstadoValeCompra::Aprobado, 'aprobado_at' => now()->subDays(3), 'total' => 995, 'motivo' => 'Repuestos para la OT-00012',
    ]);
    $vencido->detalles()->create(['articulo_id' => $llanta->id, 'descripcion' => 'Llanta', 'cantidad' => 2, 'precio_unitario' => 497.5, 'total' => 995]);

    $pagado = ValeCompra::factory()->for($proveedor)->create([
        'estado' => EstadoValeCompra::Aprobado, 'aprobado_at' => now(), 'total' => 349.90, 'moneda' => Moneda::Dolares,
    ]);
    PagoCompra::factory()->for($pagado, 'vale')->create(['monto' => 349.90, 'numero_operacion' => '00123456']);

    ValeGasto::factory()->create(['area' => AreaGasto::Ti, 'concepto' => 'Cámaras traseras AHD', 'beneficiario' => 'Computactus', 'monto' => 1879.50]);

    actingAs(actorConRol('gerencia'));

    // Todo en una sola cadena: guardada en una variable, la página se
    // vuelve a visitar en cada llamada y pierde el filtro.
    visit('/compras-y-gastos')
        ->on()->desktop()
        ->assertNoJavaScriptErrors()
        ->assertSee('Compras y gastos')
        ->assertSee($vencido->numero())
        ->assertSee('Multi-Repuestos Diesel S.R.L.')
        ->assertSee('Cámaras traseras AHD')
        ->assertSee('Vencido')
        ->assertSee('S/ 995.00')
        ->assertSee('$ 349.90')
        ->screenshot(fullPage: true, filename: 'compras-y-gastos')
        // «Por pagar» deja solo lo que se debe.
        ->click('button:has-text("Por pagar")')
        ->assertQueryStringHas('estado', 'por_pagar')
        ->assertSee($vencido->numero())
        ->assertDontSee('Cámaras traseras AHD')
        // Y desde el proveedor se llega a su ficha.
        ->click('table a[href*="/almacen/proveedores/"]')
        ->assertNoJavaScriptErrors()
        ->assertSee('RUC 20455555551')
        ->assertSee('Se le debe')
        ->assertSee('Qué se le compra')
        ->assertSee('LLANTA 295/80 R22.5')
        ->assertSee('00123456')
        ->screenshot(fullPage: true, filename: 'ficha-de-proveedor');
});

it('lista los proveedores con sus pedidos y lo que se les debe', function (): void {
    $proveedor = Proveedor::factory()->create(['razon_social' => 'Vedmotor', 'nombre_comercial' => null]);
    ValeCompra::factory()->for($proveedor)->create(['estado' => EstadoValeCompra::Aprobado, 'aprobado_at' => now(), 'total' => 350]);

    actingAs(actorConRol('gerencia'));

    visit('/almacen/proveedores')
        ->on()->desktop()
        ->assertNoJavaScriptErrors()
        ->assertSee('1 pedido')
        ->assertSee('Se le debe S/ 350.00')
        ->click('button:has-text("Más frecuentes")')
        ->assertSee('Vedmotor')
        ->screenshot(fullPage: true, filename: 'proveedores-con-pedidos');
});

it('reconoce el RUC de quien factura al pedir un vale de gasto y lo muestra en el vale', function (): void {
    $proveedor = Proveedor::factory()->create(['razon_social' => 'Lavadero Misti E.I.R.L.', 'nombre_comercial' => null, 'ruc' => '20455555551']);
    $operaciones = actorConRol('operaciones');
    $vale = ValeGasto::factory()->for($proveedor)->create([
        'solicitado_por' => $operaciones->id, 'concepto' => 'Lavado de la cisterna', 'beneficiario' => 'Lavadero de la entrada',
    ]);

    actingAs($operaciones);

    visit('/gastos')
        ->on()->desktop()
        ->assertNoJavaScriptErrors()
        ->click('button[data-slot="button"]:has-text("Pedir vale")')
        ->assertSee('RUC de quien factura (opcional)')
        ->fill('input[placeholder="20123456789"]', '20455555551')
        ->assertSee('Lavadero Misti E.I.R.L. ya está en el padrón de proveedores.')
        ->assertValue('input[placeholder="Persona o empresa"]', 'Lavadero Misti E.I.R.L.')
        ->screenshot(fullPage: true, filename: 'pedir-vale-con-ruc')
        ->navigate("/gastos/{$vale->id}")
        ->assertNoJavaScriptErrors()
        ->assertSee('RUC 20455555551')
        ->assertSee('Lavadero Misti E.I.R.L.')
        ->click('button:has-text("Cambiar el RUC")')
        ->assertSee('RUC de quien factura')
        ->screenshot(fullPage: true, filename: 'vale-de-gasto-con-ruc');
});

it('resume para qué es un vale con muchas unidades sin desbordar la tabla', function (): void {
    $vale = ValeGasto::factory()->create(['area' => AreaGasto::Ti, 'concepto' => 'Cámaras traseras AHD']);
    $vale->vehiculos()->attach(Vehiculo::factory()->count(10)->create(['tipo' => TipoVehiculo::Tracto])->modelKeys());

    actingAs(actorConRol('gerencia'));

    visit('/gastos')
        ->on()->desktop()
        ->assertNoJavaScriptErrors()
        ->assertSee('y 8 más')
        ->assertSee('Por aprobar')
        ->assertScript('document.querySelector("table").parentElement.scrollWidth <= document.querySelector("table").parentElement.clientWidth')
        ->screenshot(fullPage: true, filename: 'vales-de-gasto-con-muchas-unidades');
});
