<?php

use App\Enums\AreaGasto;
use App\Enums\EstadoValeCompra;
use App\Enums\Moneda;
use App\Enums\Permiso;
use App\Models\PagoCompra;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\ValeCompra;
use App\Models\ValeGasto;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
 * El registro de compras y gastos: todos los pedidos de compra y los vales
 * de gasto en una lista, con lo pedido, lo pagado y lo que se debe.
 */

/** Un pedido de compra ya aprobado. */
function pedidoAprobado(array $atributos = []): ValeCompra
{
    return ValeCompra::factory()->create([
        'estado' => EstadoValeCompra::Aprobado,
        'aprobado_at' => now(),
        ...$atributos,
    ]);
}

/** Las filas del registro con esos filtros, como las recibe la pantalla. */
function filasDelRegistro(User $usuario, array $filtros = []): array
{
    return actingAs($usuario)
        ->get(route('compras-gastos.index', $filtros))
        ->assertOk()
        ->inertiaProps('egresos.data');
}

it('lists purchase orders and expense vouchers together, with what was asked, what was paid and what is owed', function (): void {
    $gerente = actorConRol('gerencia');

    $parcial = pedidoAprobado(['total' => 1000]);
    PagoCompra::factory()->for($parcial, 'vale')->create(['monto' => 400]);
    // Un pago anulado no cuenta como pagado.
    PagoCompra::factory()->for($parcial, 'vale')->create(['monto' => 100, 'anulado_at' => now(), 'motivo_anulacion' => 'Duplicado']);

    $enDolares = pedidoAprobado(['total' => 200, 'moneda' => Moneda::Dolares]);
    PagoCompra::factory()->for($enDolares, 'vale')->create(['monto' => 200]);

    $porAprobar = ValeCompra::factory()->create(['total' => 300]);
    $anulado = pedidoAprobado(['total' => 999, 'anulado_at' => now(), 'motivo_anulacion' => 'Se pidió por error']);

    $pagado = ValeGasto::factory()->aprobado()->create(['monto' => 150, 'pagado_at' => now(), 'fecha_pago' => now(), 'beneficiario' => 'Computactus']);
    $pedido = ValeGasto::factory()->create(['monto' => 80, 'area' => AreaGasto::Ti]);

    actingAs($gerente)
        ->get(route('compras-gastos.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('compras-gastos/index')
            ->where('egresos.total', 6)
            ->where('cuentas', ['todos' => 6, 'por_aprobar' => 2, 'por_pagar' => 1, 'pagado' => 2, 'sin_efecto' => 1])
            // Los soles y los dólares no se suman; lo anulado no cuenta.
            ->where('totales.0.moneda', 'PEN')
            ->where('totales.0.pedido', 1530)
            ->where('totales.0.pagado', 550)
            ->where('totales.0.por_pagar', 600)
            ->where('totales.0.por_aprobar', 380)
            ->where('totales.1.moneda', 'USD')
            ->where('totales.1.pedido', 200)
            ->where('totales.1.pagado', 200)
            ->where('totales.1.por_pagar', 0));

    $filas = collect(filasDelRegistro($gerente))->keyBy('numero');

    expect($filas[$parcial->numero()])
        ->tipo->toBe('compra')
        ->estado->toBe('pago_parcial')
        ->pagado->toEqual(400)
        ->por_pagar->toEqual(600)
        ->url->toBe(route('almacen.compras.show', $parcial))
        ->and($filas[$enDolares->numero()])->estado->toBe('pagado')->simbolo->toBe('$')
        ->and($filas[$porAprobar->numero()])->estado->toBe('por_aprobar')->por_pagar->toEqual(0)
        ->and($filas[$anulado->numero()])->estado->toBe('anulado')->grupo->toBe('sin_efecto')
        ->and($filas[$pagado->numero()])
        ->tipo->toBe('gasto')
        ->estado->toBe('pagado')
        ->a_quien->toBe('Computactus')
        ->pagado->toEqual(150)
        ->and($filas[$pedido->numero()])->estado->toBe('por_aprobar')->area->toBe('ti');
});

it('narrows the list by state, kind, area, text and month', function (): void {
    $gerente = actorConRol('gerencia');

    travelTo('2026-11-10 15:00:00');
    $deNoviembre = pedidoAprobado(['total' => 500, 'proveedor_id' => Proveedor::factory()->create(['razon_social' => 'Multi-Repuestos Diesel S.R.L.', 'ruc' => '20455555551'])]);

    travelTo('2026-12-02 15:00:00');
    $pagado = pedidoAprobado(['total' => 100]);
    PagoCompra::factory()->for($pagado, 'vale')->create(['monto' => 100]);
    $deTi = ValeGasto::factory()->create(['area' => AreaGasto::Ti, 'concepto' => 'Cámaras traseras']);

    $numeros = fn (array $filtros): array => collect(filasDelRegistro($gerente, $filtros))->pluck('numero')->all();

    expect($numeros(['estado' => 'por_pagar']))->toBe([$deNoviembre->numero()])
        ->and($numeros(['estado' => 'pagado']))->toBe([$pagado->numero()])
        ->and($numeros(['tipo' => 'gasto']))->toBe([$deTi->numero()])
        ->and($numeros(['area' => 'ti']))->toBe([$deTi->numero()])
        ->and($numeros(['buscar' => 'multi-repuestos']))->toBe([$deNoviembre->numero()])
        ->and($numeros(['buscar' => '20455555551']))->toBe([$deNoviembre->numero()])
        ->and($numeros(['buscar' => 'cámaras']))->toBe([$deTi->numero()])
        ->and($numeros(['mes' => '2026-11']))->toBe([$deNoviembre->numero()])
        ->and($numeros(['desde' => '2026-12-01', 'hasta' => '2026-12-31']))->toEqualCanonicalizing([$pagado->numero(), $deTi->numero()])
        // Lo más nuevo va primero, y un filtro que no se entiende se ignora.
        ->and($numeros(['estado' => 'cualquiera', 'mes' => 'diciembre']))->toHaveCount(3)->{0}->toBe($deTi->numero());
});

it('counts a month by the day of the operation, not by the server clock', function (): void {
    $gerente = actorConRol('gerencia');

    // Las 21:00 del 30 de noviembre en Lima ya son 1 de diciembre en UTC.
    travelTo('2026-12-01 02:00:00');
    $pedido = ValeCompra::factory()->create(['total' => 50]);

    expect(collect(filasDelRegistro($gerente, ['mes' => '2026-11']))->pluck('numero')->all())->toBe([$pedido->numero()])
        ->and(filasDelRegistro($gerente, ['mes' => '2026-12']))->toBeEmpty()
        ->and(filasDelRegistro($gerente)[0]['fecha'])->toBe('2026-11-30');
});

it('flags what is past its payment date', function (): void {
    $gerente = actorConRol('gerencia');

    travelTo('2026-12-03 15:00:00');
    $vencido = pedidoAprobado(['total' => 350, 'aprobado_at' => '2026-12-01 15:00:00']);
    $aCredito = pedidoAprobado(['total' => 228.87, 'forma_pago' => 'credito', 'dias_credito' => 30, 'aprobado_at' => '2026-12-02 15:00:00']);

    actingAs($gerente)
        ->get(route('compras-gastos.index'))
        ->assertInertia(fn (Assert $page) => $page->where('vencidos', 1));

    $filas = collect(filasDelRegistro($gerente))->keyBy('numero');

    expect($filas[$vencido->numero()])->vencido->toBeTrue()->vence_el->toBe('2026-12-01')
        ->and($filas[$aCredito->numero()])->vencido->toBeFalse()->vence_el->toBe('2027-01-01');
});

it('is only for who keeps the money', function (string $rol): void {
    actingAs(actorConRol($rol))->get(route('compras-gastos.index'))->assertForbidden();
    actingAs(actorConRol($rol))->get(route('compras-gastos.exportar'))->assertForbidden();
})->with(['operaciones', 'facturacion', 'abastecimiento', 'ti', 'mecanico']);

it('shows each person only the documents they may see', function (): void {
    $pedido = pedidoAprobado(['total' => 100]);
    ValeGasto::factory()->create();

    // Quien paga a proveedores pero no ve los vales de las áreas.
    Role::findOrCreate('pagador', 'web')->syncPermissions([Permiso::ComprasVer->value, Permiso::ComprasPagar->value]);
    $pagador = User::factory()->create()->assignRole('pagador');

    expect(collect(filasDelRegistro($pagador))->pluck('numero')->all())->toBe([$pedido->numero()]);
});

it('downloads what is on screen as a workbook, with the payments on their own sheet', function (): void {
    travelTo('2026-12-03 15:00:00');
    $gerente = actorConRol('gerencia');

    $pedido = pedidoAprobado(['total' => 1000, 'proveedor_id' => Proveedor::factory()->create(['razon_social' => 'Vedmotor', 'ruc' => '20455555551'])]);
    PagoCompra::factory()->for($pedido, 'vale')->create(['monto' => 400, 'fecha' => '2026-12-02', 'numero_operacion' => '00123456']);
    $vale = ValeGasto::factory()->aprobado()->create(['monto' => 150, 'pagado_at' => now(), 'fecha_pago' => '2026-12-03', 'beneficiario' => 'Computactus', 'numero_operacion' => '777']);
    ValeGasto::factory()->create(['beneficiario' => 'No sale: está por aprobar']);

    $respuesta = actingAs($gerente)->get(route('compras-gastos.exportar', ['estado' => 'pagado', 'tipo' => 'gasto']));
    $respuesta->assertDownload('compras-y-gastos-2026-12-03.xlsx');

    $libro = IOFactory::load(actingAs($gerente)->get(route('compras-gastos.exportar'))->baseResponse->getFile()->getPathname());
    $documentos = $libro->getSheetByName('Compras y gastos')->toArray(null, true, false, false);
    $pagos = $libro->getSheetByName('Pagos')->toArray(null, true, false, false);

    expect($documentos[0][0])->toBe('Compras y gastos al 03/12/2026')
        ->and($documentos[2][0])->toBe('Documento')
        ->and(array_column(array_slice($documentos, 3), 0))->toHaveCount(3)->toContain($pedido->numero(), $vale->numero());

    $fila = collect(array_slice($documentos, 3))->firstWhere(0, $pedido->numero());

    expect($fila[5])->toBe('Vedmotor')
        ->and($fila[6])->toBe('20455555551')
        ->and($fila[8])->toBe('Pago parcial')
        ->and($fila[10])->toEqual(1000)
        ->and($fila[11])->toEqual(400)
        ->and($fila[12])->toEqual(600);

    // Un renglón por pago: el del pedido y el del vale, el más nuevo primero.
    expect(array_slice($pagos, 3))->toHaveCount(2)
        ->and($pagos[3][1])->toBe($vale->numero())
        ->and($pagos[3][4])->toEqual(150)
        ->and($pagos[4][1])->toBe($pedido->numero())
        ->and($pagos[4][4])->toEqual(400)
        ->and($pagos[4][7])->toBe('00123456');

    // Con filtros sale solo lo filtrado.
    $filtrado = IOFactory::load($respuesta->baseResponse->getFile()->getPathname())->getSheetByName('Compras y gastos')->toArray(null, true, false, false);

    expect(array_column(array_slice($filtrado, 3), 0))->toBe([$vale->numero()]);
});
