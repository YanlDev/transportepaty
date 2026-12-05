<?php

use App\Enums\TipoIngreso;
use App\Enums\TipoMovimientoAlmacen;
use App\Enums\TipoMovimientoEquipamiento;
use App\Models\Articulo;
use App\Models\IngresoAlmacen;
use App\Models\MovimientoAlmacen;
use App\Models\MovimientoEquipamiento;
use App\Models\PiezaEquipamiento;
use App\Models\Vehiculo;
use App\Services\EquipamientoDeUnidades;
use App\Services\Kardex;
use App\Services\ReingresosDeEquipamiento;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
 * Los reingresos al almacén: el equipamiento que una unidad ya no va a
 * llevar y todavía sirve vuelve al stock como segunda mano, sin costo, para
 * entregarlo a otra unidad antes de comprar otro. El reloj queda en
 * diciembre de 2026, el mes abierto del almacén.
 */
beforeEach(function (): void {
    travelTo('2026-12-05 15:00:00');

    $this->unidad = Vehiculo::factory()->create(['placa' => 'VEP-897']);
});

/**
 * @param  array<string, mixed>  $extra
 */
function devolverAlAlmacen(Vehiculo $unidad, string $nombre, int $cantidad = 1, array $extra = []): TestResponse
{
    return actingAs(deTaller())->post(route('mantenimiento.equipamiento.reingresos.store', $unidad), [
        'item_equipamiento_id' => item($nombre)->id,
        'cantidad' => $cantidad,
        'fecha' => '2026-12-04',
        ...$extra,
    ]);
}

/** El artículo del almacén que corresponde al ítem. */
function articuloDe(string $nombre): Articulo
{
    return Articulo::query()->findOrFail(item($nombre)->refresh()->articulo_id);
}

/** El almacén le entrega a la unidad, con un vale a su nombre. */
function entregarA(Vehiculo $unidad, Articulo $articulo, float $cantidad = 1): TestResponse
{
    return actingAs(actorConRol('admin'))->post(route('almacen.salidas.store'), [
        'fecha' => '2026-12-05',
        'entregado_a' => 'Juan Quispe',
        'destino' => 'unidad',
        'vehiculo_id' => $unidad->id,
        'detalles' => [['articulo_id' => $articulo->id, 'cantidad' => $cantidad]],
    ]);
}

/**
 * @return array<int, float>
 */
function segundaMano(): array
{
    return app(ReingresosDeEquipamiento::class)->segundaMano();
}

it('returns to the warehouse what still works: it leaves the unit and enters the stock at no cost', function (): void {
    levantar($this->unidad, ['Conos de seguridad' => [4, 0]])->assertSessionHasNoErrors()->assertRedirect();

    devolverAlAlmacen($this->unidad, 'Conos de seguridad', 2, ['motivo' => 'La unidad pasa a carga general'])
        ->assertSessionHasNoErrors()->assertRedirect();

    $articulo = articuloDe('Conos de seguridad');
    $ingreso = IngresoAlmacen::query()->sole();
    $kardex = MovimientoAlmacen::query()->where('articulo_id', $articulo->id)->sole();
    $movimiento = MovimientoEquipamiento::query()->where('tipo', TipoMovimientoEquipamiento::Reingreso)->sole();

    expect(filaDe($this->unidad, 'Conos de seguridad')['asignado'])->toBe(2)
        ->and((float) $articulo->stock)->toBe(2.0)
        // Ya se pagó cuando se compró: no le suma valor al almacén.
        ->and((float) $articulo->valor)->toBe(0.0)
        ->and($ingreso->tipo)->toBe(TipoIngreso::Reingreso)
        ->and($ingreso->vehiculo_id)->toBe($this->unidad->id)
        ->and($ingreso->documento())->toBe($ingreso->numero().' · Reingreso VEP-897')
        ->and($kardex->tipo)->toBe(TipoMovimientoAlmacen::Reingreso)
        ->and((float) $kardex->entrada)->toBe(2.0)
        ->and($kardex->vehiculo_id)->toBe($this->unidad->id)
        ->and($movimiento->ingreso_almacen_id)->toBe($ingreso->id)
        ->and($movimiento->motivo)->toBe('La unidad pasa a carga general')
        ->and(segundaMano())->toBe([$articulo->id => 2.0]);

    // No puede devolver más de lo que tiene, ni con fecha de un mes cerrado.
    devolverAlAlmacen($this->unidad, 'Conos de seguridad', 3)->assertSessionHasErrors('cantidad');
    devolverAlAlmacen($this->unidad, 'Conos de seguridad', 1, ['fecha' => '2026-11-28'])->assertSessionHasErrors('fecha');

    expect(IngresoAlmacen::query()->count())->toBe(1);

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.show', $this->unidad))
        ->assertInertia(fn ($page) => $page
            ->where('movimientos.0.tipo', 'reingreso')
            ->where('movimientos.0.tipo_label', 'Devuelto al almacén')
            ->where('movimientos.0.entra', false)
            ->where('movimientos.0.cantidad', 2)
        );
});

it('shows the second hand stock so nobody buys what the warehouse already has, and hands it out first', function (): void {
    levantar($this->unidad, ['Conos de seguridad' => [4, 0]])->assertSessionHasNoErrors()->assertRedirect();
    devolverAlAlmacen($this->unidad, 'Conos de seguridad', 2)->assertSessionHasNoErrors()->assertRedirect();

    $articulo = articuloDe('Conos de seguridad');
    $deEsteArticulo = fn (array $articulos): array => collect($articulos)->firstWhere('id', $articulo->id);

    actingAs(actorConRol('admin'))
        ->get(route('almacen.index', ['buscar' => $articulo->codigo]))
        ->assertInertia(fn ($page) => $page->where('articulos.data', fn ($articulos): bool => $deEsteArticulo(collect($articulos)->all())['segunda_mano'] == 2
            && $deEsteArticulo(collect($articulos)->all())['stock'] == 2));

    actingAs(actorConRol('admin'))
        ->get(route('almacen.compras.create'))
        ->assertInertia(fn ($page) => $page->where('articulos', fn ($articulos): bool => $deEsteArticulo(collect($articulos)->all())['segunda_mano'] == 2));

    actingAs(actorConRol('admin'))
        ->get(route('almacen.articulos.show', $articulo))
        ->assertInertia(fn ($page) => $page->where('articulo.segunda_mano', fn ($cantidad): bool => $cantidad == 2));

    actingAs(actorConRol('admin'))
        ->get(route('almacen.ingresos.index', ['tipo' => 'reingreso']))
        ->assertInertia(fn ($page) => $page
            ->has('ingresos.data', 1)
            ->where('ingresos.data.0.tipo', 'reingreso')
            ->where('ingresos.data.0.vehiculo', 'VEP-897')
        );

    // Lo usado sale primero: entregar uno a otra unidad deja uno de segunda mano.
    $otra = Vehiculo::factory()->create();
    entregarA($otra, $articulo)->assertSessionHasNoErrors();

    expect(segundaMano())->toBe([$articulo->id => 1.0])
        ->and(app(EquipamientoDeUnidades::class)->asignado($otra, item('Conos de seguridad')))->toBe(1);

    // Comprar nuevos no cambia cuántos son de segunda mano.
    $compra = IngresoAlmacen::factory()->create(['fecha' => '2026-12-05']);
    $compra->detalles()->create([
        'articulo_id' => $articulo->id, 'cantidad' => 3, 'precio_unitario' => 40, 'factor' => 1,
        'cantidad_base' => 3, 'costo_unitario' => 40, 'costo_total' => 120,
    ]);
    app(Kardex::class)->registrarIngreso($compra);

    expect(segundaMano())->toBe([$articulo->id => 1.0])
        ->and((float) $articulo->refresh()->stock)->toBe(4.0);

    // Y cuando sale todo, ya no queda nada usado.
    entregarA($otra, $articulo, 4)->assertSessionHasNoErrors();

    expect(segundaMano())->toBe([]);
});

it('keeps the code of a piece that goes back to the warehouse, and gives that same code to the unit that gets it', function (): void {
    levantar($this->unidad, ['Extintor' => [1, 0]])->assertSessionHasNoErrors()->assertRedirect();
    $pieza = PiezaEquipamiento::query()->sole();

    // Lo que va por pieza se devuelve diciendo cuál.
    devolverAlAlmacen($this->unidad, 'Extintor')->assertSessionHasErrors('pieza_equipamiento_id');
    devolverAlAlmacen($this->unidad, 'Extintor', 1, ['pieza_equipamiento_id' => $pieza->id])
        ->assertSessionHasNoErrors()->assertRedirect();

    expect($pieza->refresh()->vehiculo_id)->toBeNull()
        ->and($pieza->baja_at)->toBeNull()
        ->and(filaDe($this->unidad, 'Extintor')['asignado'])->toBe(0);

    $otra = Vehiculo::factory()->create(['placa' => 'BUK-886']);
    entregarA($otra, articuloDe('Extintor'))->assertSessionHasNoErrors();

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.show', $otra))
        ->assertInertia(fn ($page) => $page
            ->where('piezasEnAlmacen.'.item('Extintor')->id.'.0.codigo', $pieza->codigo)
            ->where('piezasEnAlmacen.'.item('Extintor')->id.'.0.vino_de', 'VEP-897')
        );

    actingAs(deTaller())
        ->post(route('mantenimiento.equipamiento.piezas.store', $otra), ['item_equipamiento_id' => item('Extintor')->id, 'pieza_equipamiento_id' => $pieza->id])
        ->assertSessionHasNoErrors()->assertRedirect();

    $delaOtra = filaDe($otra, 'Extintor');

    expect($pieza->refresh()->vehiculo_id)->toBe($otra->id)
        ->and(PiezaEquipamiento::query()->count())->toBe(1)
        ->and($delaOtra['sin_codigo'])->toBe(0)
        ->and($delaOtra['piezas'][0]['codigo'])->toBe($pieza->codigo);

    // Ya no está en el almacén: no se le puede poner a nadie más.
    actingAs(deTaller())
        ->post(route('mantenimiento.equipamiento.piezas.store', $this->unidad), ['item_equipamiento_id' => item('Extintor')->id, 'pieza_equipamiento_id' => $pieza->id])
        ->assertSessionHasErrors('pieza_equipamiento_id');
});

it('undoes a return from the unit or from the warehouse, and brings everything back', function (): void {
    levantar($this->unidad, ['Extintor' => [1, 0], 'Conos de seguridad' => [4, 0]])->assertSessionHasNoErrors()->assertRedirect();
    $pieza = PiezaEquipamiento::query()->sole();

    devolverAlAlmacen($this->unidad, 'Extintor', 1, ['pieza_equipamiento_id' => $pieza->id])->assertSessionHasNoErrors()->assertRedirect();
    devolverAlAlmacen($this->unidad, 'Conos de seguridad', 2)->assertSessionHasNoErrors()->assertRedirect();

    $deExtintor = MovimientoEquipamiento::query()->where('pieza_equipamiento_id', $pieza->id)->where('tipo', TipoMovimientoEquipamiento::Reingreso)->sole();
    $deConos = MovimientoEquipamiento::query()->where('tipo', TipoMovimientoEquipamiento::Reingreso)->whereNull('pieza_equipamiento_id')->sole();

    // Desde la ficha de la unidad.
    actingAs(actorConRol('admin'))
        ->post(route('mantenimiento.equipamiento.movimientos.anular', $deExtintor), ['motivo' => 'Se devolvió el que no era'])
        ->assertSessionHasNoErrors()->assertRedirect();

    expect($pieza->refresh()->vehiculo_id)->toBe($this->unidad->id)
        ->and($deExtintor->refresh()->estaAnulado())->toBeTrue()
        ->and($deExtintor->ingreso->estaAnulado())->toBeTrue()
        ->and((float) articuloDe('Extintor')->stock)->toBe(0.0)
        ->and(filaDe($this->unidad, 'Extintor')['asignado'])->toBe(1);

    // Desde el ingreso, en el almacén.
    actingAs(actorConRol('admin'))
        ->post(route('almacen.ingresos.anular', $deConos->ingreso_almacen_id), ['motivo' => 'No llegaron al almacén'])
        ->assertSessionHasNoErrors()->assertRedirect();

    expect($deConos->refresh()->estaAnulado())->toBeTrue()
        ->and((float) articuloDe('Conos de seguridad')->stock)->toBe(0.0)
        ->and(filaDe($this->unidad, 'Conos de seguridad')['asignado'])->toBe(4)
        ->and(segundaMano())->toBe([]);
});

it('does not undo a return once the warehouse handed out what it received', function (): void {
    levantar($this->unidad, ['Conos de seguridad' => [4, 0]])->assertSessionHasNoErrors()->assertRedirect();
    devolverAlAlmacen($this->unidad, 'Conos de seguridad', 2)->assertSessionHasNoErrors()->assertRedirect();

    entregarA(Vehiculo::factory()->create(), articuloDe('Conos de seguridad'), 2)->assertSessionHasNoErrors();

    $movimiento = MovimientoEquipamiento::query()->where('tipo', TipoMovimientoEquipamiento::Reingreso)->sole();

    actingAs(actorConRol('admin'))
        ->post(route('mantenimiento.equipamiento.movimientos.anular', $movimiento), ['motivo' => 'Se registró por error'])
        ->assertSessionHasErrors();

    expect($movimiento->refresh()->estaAnulado())->toBeFalse()
        ->and(filaDe($this->unidad, 'Conos de seguridad')['asignado'])->toBe(2);
});

it('only lets whoever lifts the unit return its equipment', function (): void {
    levantar($this->unidad, ['Conos de seguridad' => [4, 0]])->assertSessionHasNoErrors()->assertRedirect();

    actingAs(actorConRol('abastecimiento'))
        ->post(route('mantenimiento.equipamiento.reingresos.store', $this->unidad), [
            'item_equipamiento_id' => item('Conos de seguridad')->id, 'cantidad' => 1, 'fecha' => '2026-12-04',
        ])
        ->assertForbidden();

    expect(IngresoAlmacen::query()->count())->toBe(0);
});
