<?php

use App\Enums\EstadoValeCompra;
use App\Enums\Moneda;
use App\Enums\Permiso;
use App\Models\Articulo;
use App\Models\PagoCompra;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\ValeCompra;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
 * La ficha de un proveedor: lo que se le compró, lo que se le pagó, lo que
 * se le debe, qué se le compra y a qué precio. Sale de sus pedidos de compra.
 */

/** Un pedido aprobado a ese proveedor, con sus líneas. */
function pedidoA(Proveedor $proveedor, array $atributos = [], array $lineas = []): ValeCompra
{
    $pedido = ValeCompra::factory()->for($proveedor)->create([
        'estado' => EstadoValeCompra::Aprobado,
        'aprobado_at' => now(),
        ...$atributos,
    ]);

    foreach ($lineas as $linea) {
        $pedido->detalles()->create([
            'descripcion' => 'Línea del pedido',
            'cantidad' => 1,
            'total' => ($linea['cantidad'] ?? 1) * $linea['precio_unitario'],
            ...$linea,
        ]);
    }

    return $pedido;
}

it('sums up what was bought from a supplier, what was paid and what is owed', function (): void {
    travelTo('2026-12-03 15:00:00');
    $proveedor = Proveedor::factory()->create(['razon_social' => 'J.CH. Comercial S.A.', 'cuenta_pago' => 'BCP 215-1234567-0-11']);

    $viejo = pedidoA($proveedor, ['total' => 1000, 'created_at' => '2026-11-10 15:00:00', 'aprobado_at' => '2026-11-10 15:00:00']);
    PagoCompra::factory()->for($viejo, 'vale')->create(['monto' => 400, 'fecha' => '2026-11-12', 'numero_operacion' => '00123456']);
    PagoCompra::factory()->for($viejo, 'vale')->create(['monto' => 50, 'anulado_at' => now(), 'motivo_anulacion' => 'Duplicado']);

    $enDolares = pedidoA($proveedor, ['total' => 349.90, 'moneda' => Moneda::Dolares]);
    PagoCompra::factory()->for($enDolares, 'vale')->create(['monto' => 349.90, 'fecha' => '2026-12-03']);

    // Ni lo que espera aprobación, ni lo anulado, ni lo de otro proveedor es
    // algo que se le compró.
    ValeCompra::factory()->for($proveedor)->create(['total' => 80]);
    pedidoA($proveedor, ['total' => 999, 'anulado_at' => now(), 'motivo_anulacion' => 'Se pidió por error']);
    pedidoA(Proveedor::factory()->create(), ['total' => 5000]);

    actingAs(actorConRol('gerencia'))
        ->get(route('almacen.proveedores.show', $proveedor))
        ->assertInertia(fn (Assert $page) => $page
            ->component('almacen/proveedores/show')
            ->where('proveedor.razon_social', 'J.CH. Comercial S.A.')
            ->where('proveedor.cuenta_pago', 'BCP 215-1234567-0-11')
            ->where('compras.resumen.documentos', 2)
            ->where('compras.resumen.por_aprobar', 1)
            ->where('compras.resumen.vencidos', 1)
            ->where('compras.resumen.primero', '2026-11-10')
            ->where('compras.resumen.ultimo', '2026-12-03')
            ->where('compras.resumen.ultimo_pago', '2026-12-03')
            ->where('compras.resumen.montos.0', ['moneda' => 'PEN', 'simbolo' => 'S/', 'comprado' => 1000, 'pagado' => 400, 'por_pagar' => 600])
            ->where('compras.resumen.montos.1', ['moneda' => 'USD', 'simbolo' => '$', 'comprado' => 349.9, 'pagado' => 349.9, 'por_pagar' => 0])
            // Todos sus pedidos, del más nuevo al más viejo.
            ->has('compras.documentos', 4)
            ->where('compras.documentos.3.numero', $viejo->numero())
            ->where('compras.documentos.3.estado', 'pago_parcial')
            // Sus pagos sin los anulados, el más nuevo primero.
            ->has('compras.pagos', 2)
            ->where('compras.pagos.0.pedido', $enDolares->numero())
            ->where('compras.pagos.0.simbolo', '$')
            ->where('compras.pagos.1.monto', 400)
            ->where('compras.pagos.1.numero_operacion', '00123456'));
});

it('tells what is bought from the supplier and whether the last price went up', function (): void {
    $proveedor = Proveedor::factory()->create();
    $llanta = Articulo::factory()->create(['nombre' => 'LLANTA 295/80 R22.5']);

    travelTo('2026-11-10 15:00:00');
    pedidoA($proveedor, ['total' => 700], [
        ['articulo_id' => $llanta->id, 'cantidad' => 2, 'precio_unitario' => 300],
        ['es_servicio' => true, 'descripcion' => 'Enllante y balanceo', 'precio_unitario' => 100],
    ]);

    travelTo('2026-12-02 15:00:00');
    $ultimo = pedidoA($proveedor, ['total' => 1400], [
        ['articulo_id' => $llanta->id, 'cantidad' => 4, 'precio_unitario' => 350],
    ]);
    // Lo pedido que no se aprobó no es un precio al que se compró.
    $pedido = ValeCompra::factory()->for($proveedor)->create(['total' => 9999]);
    $pedido->detalles()->create(['articulo_id' => $llanta->id, 'descripcion' => 'Llanta', 'cantidad' => 1, 'precio_unitario' => 9999, 'total' => 9999]);

    actingAs(actorConRol('gerencia'))
        ->get(route('almacen.proveedores.show', $proveedor))
        ->assertInertia(fn (Assert $page) => $page
            ->has('compras.articulos', 2)
            // Lo más pedido va arriba.
            ->where('compras.articulos.0.nombre', 'LLANTA 295/80 R22.5')
            ->where('compras.articulos.0.veces', 2)
            ->where('compras.articulos.0.cantidad', 6)
            ->where('compras.articulos.0.ultimo_precio', 350)
            ->where('compras.articulos.0.precio_anterior', 300)
            ->where('compras.articulos.0.ultima_fecha', '2026-12-02')
            ->where('compras.articulos.0.ultimo_pedido', $ultimo->numero())
            ->where('compras.articulos.1.nombre', 'Enllante y balanceo')
            ->where('compras.articulos.1.es_servicio', true)
            ->where('compras.articulos.1.precio_anterior', null));
});

it('lists the suppliers with their orders and what is owed, the most frequent first when asked', function (): void {
    $frecuente = Proveedor::factory()->create(['razon_social' => 'Zeta Repuestos']);
    $otro = Proveedor::factory()->create(['razon_social' => 'Alfa Lubricantes']);

    $conDeuda = pedidoA($frecuente, ['total' => 1000]);
    PagoCompra::factory()->for($conDeuda, 'vale')->create(['monto' => 250]);
    pedidoA($frecuente, ['total' => 200, 'moneda' => Moneda::Dolares]);
    pedidoA($otro, ['total' => 90]);
    ValeCompra::factory()->for($otro)->create(['total' => 80]);

    $gerente = actorConRol('gerencia');

    actingAs($gerente)
        ->get(route('almacen.proveedores.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('veCompras', true)
            // Sin pedirlo, sigue en orden alfabético.
            ->where('proveedores.data.0.razon_social', 'Alfa Lubricantes')
            ->where('proveedores.data.0.pedidos.documentos', 1)
            ->where('proveedores.data.1.pedidos.documentos', 2)
            ->where('proveedores.data.1.pedidos.montos.0.comprado', 1000)
            ->where('proveedores.data.1.pedidos.montos.0.por_pagar', 750)
            ->where('proveedores.data.1.pedidos.montos.1.moneda', 'USD')
            ->where('proveedores.data.1.pedidos.montos.1.por_pagar', 200));

    actingAs($gerente)
        ->get(route('almacen.proveedores.index', ['orden' => 'frecuentes']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filtros.orden', 'frecuentes')
            ->where('proveedores.data.0.razon_social', 'Zeta Repuestos'));
});

it('keeps the money of a supplier away from who does not see the purchases', function (): void {
    $proveedor = Proveedor::factory()->create();
    pedidoA($proveedor, ['total' => 1000]);

    // Alguien que entra al almacén a ver el stock, pero no ve las compras.
    Role::findOrCreate('bodega', 'web')->syncPermissions([Permiso::AlmacenVer->value]);
    $bodeguero = User::factory()->create()->assignRole('bodega');

    actingAs($bodeguero)
        ->get(route('almacen.proveedores.show', $proveedor))
        ->assertInertia(fn (Assert $page) => $page->where('compras', null)->has('proveedor'));

    actingAs($bodeguero)
        ->get(route('almacen.proveedores.index'))
        ->assertInertia(fn (Assert $page) => $page->where('veCompras', false)->where('proveedores.data.0.pedidos', null));

    // Y quien no entra al almacén, no entra a la ficha.
    actingAs(actorConRol('facturacion'))->get(route('almacen.proveedores.show', $proveedor))->assertForbidden();
});
