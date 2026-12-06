<?php

use App\Enums\EstadoPiezaEnAlmacen;
use App\Models\CategoriaGasto;
use App\Models\IngresoAlmacen;
use App\Models\PiezaEquipamiento;
use App\Models\RecargaEquipamiento;
use App\Models\ValeGasto;
use App\Models\Vehiculo;
use App\Services\ArticulosDeEquipamiento;
use App\Services\Kardex;
use App\Services\RecargasDeEquipamiento;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
 * La recarga de extintores: la unidad cambia el vencido por uno recargado
 * en un solo paso; el que sale espera en el almacén, se envía a un
 * proveedor y vuelve con su fecha nueva, listo para otra unidad. El gasto
 * se pide con el vale de gasto de siempre. El reloj queda en diciembre de
 * 2026, el mes abierto del almacén.
 */
beforeEach(function (): void {
    travelTo('2026-12-05 15:00:00');

    $this->unidad = Vehiculo::factory()->create(['placa' => 'VEP-897']);
    $this->otra = Vehiculo::factory()->create(['placa' => 'BUK-886']);
});

/**
 * Una unidad con su extintor, levantado: devuelve la pieza con su código.
 */
function extintorDe(Vehiculo $unidad, ?string $venceEl = null): PiezaEquipamiento
{
    levantar($unidad, ['Extintor' => [1, 0]])->assertSessionHasNoErrors()->assertRedirect();

    $pieza = PiezaEquipamiento::query()->where('vehiculo_id', $unidad->id)->sole();
    $pieza->update(['vence_el' => $venceEl]);

    return $pieza;
}

/** Un extintor recargado que el almacén tiene listo para entregar. */
function extintorListo(Vehiculo $deDonde, string $venceEl = '2027-11-30'): PiezaEquipamiento
{
    $pieza = extintorDe($deDonde, $venceEl);

    devolverAlAlmacen($deDonde, 'Extintor', 1, ['pieza_equipamiento_id' => $pieza->id])
        ->assertSessionHasNoErrors()->assertRedirect();

    return $pieza->refresh();
}

/**
 * @param  array<string, mixed>  $extra
 */
function cambiarExtintor(Vehiculo $unidad, PiezaEquipamiento $sale, ?PiezaEquipamiento $entra, array $extra = []): TestResponse
{
    return actingAs(deTaller())->post(route('mantenimiento.equipamiento.cambios.store', $unidad), [
        'pieza_sale_id' => $sale->id,
        'pieza_entra_id' => $entra?->id,
        'fecha' => '2026-12-05',
        ...$extra,
    ]);
}

/**
 * @param  list<int>  $piezas
 */
function enviarARecargar(array $piezas, string $proveedor = 'Extintores del Sur'): TestResponse
{
    return actingAs(actorConRol('admin'))->post(route('almacen.recargas.store'), [
        'piezas' => $piezas,
        'proveedor' => $proveedor,
        'fecha' => '2026-12-05',
    ]);
}

it('swaps the expired extinguisher of a unit for a recharged one in one step', function (): void {
    $vencido = extintorDe($this->unidad, '2026-11-02');
    $listo = extintorListo($this->otra);

    expect($listo->en_almacen)->toBe(EstadoPiezaEnAlmacen::Lista);

    cambiarExtintor($this->unidad, $vencido, $listo)->assertSessionHasNoErrors()->assertRedirect();

    $fila = filaDe($this->unidad, 'Extintor');

    expect($vencido->refresh()->vehiculo_id)->toBeNull()
        // El que sale no se le entrega a nadie hasta que lo recarguen.
        ->and($vencido->en_almacen)->toBe(EstadoPiezaEnAlmacen::PorRecargar)
        ->and($listo->refresh()->vehiculo_id)->toBe($this->unidad->id)
        ->and($listo->en_almacen)->toBeNull()
        // La unidad sigue con uno, ahora vigente y con su código.
        ->and($fila['asignado'])->toBe(1)
        ->and($fila['sin_codigo'])->toBe(0)
        ->and($fila['piezas'][0]['codigo'])->toBe($listo->codigo)
        ->and($fila['vencido'])->toBeFalse()
        // En el almacén queda uno: el que espera recarga.
        ->and((float) articuloDe('Extintor')->stock)->toBe(1.0)
        ->and(app(RecargasDeEquipamiento::class)->noDisponibles())->toBe([articuloDe('Extintor')->id => ['por_recargar' => 1, 'en_recarga' => 0]]);

    // El almacén no lo puede entregar con un vale, ni taller ponérselo a otra unidad.
    entregarA($this->otra, articuloDe('Extintor'))->assertSessionHasErrors('detalles.0.cantidad');

    actingAs(deTaller())
        ->get(route('mantenimiento.equipamiento.show', $this->otra))
        ->assertInertia(fn ($page) => $page->where('piezasEnAlmacen', []));

    actingAs(actorConRol('admin'))
        ->get(route('almacen.index', ['buscar' => articuloDe('Extintor')->codigo]))
        ->assertInertia(fn ($page) => $page->where('articulos.data', fn ($articulos): bool => collect($articulos)->firstWhere('id', articuloDe('Extintor')->id)['por_recargar'] === 1));
});

it('only swaps for an extinguisher that is ready in the warehouse', function (): void {
    $vencido = extintorDe($this->unidad, '2026-11-02');
    $ajeno = extintorDe($this->otra);

    // El de otra unidad no está en el almacén.
    cambiarExtintor($this->unidad, $vencido, $ajeno)->assertSessionHasErrors('pieza_entra_id');
    // Ni el suyo sale de otra unidad.
    cambiarExtintor($this->otra, $vencido, null)->assertSessionHasErrors('pieza_sale_id');
    // Y sin ninguno nuevo en el stock no hay con qué cambiarlo.
    cambiarExtintor($this->unidad, $vencido, null)->assertSessionHasErrors('pieza_entra_id');

    expect($vencido->refresh()->vehiculo_id)->toBe($this->unidad->id)
        ->and(IngresoAlmacen::query()->count())->toBe(0);
});

it('swaps for a new one from the stock, and gives it its code', function (): void {
    $vencido = extintorDe($this->unidad, '2026-11-02');
    app(ArticulosDeEquipamiento::class)->asegurar();

    // Se compró uno nuevo: está en el stock, sin código.
    $compra = IngresoAlmacen::factory()->create(['fecha' => '2026-12-02']);
    $compra->detalles()->create([
        'articulo_id' => articuloDe('Extintor')->id, 'cantidad' => 1, 'precio_unitario' => 120, 'factor' => 1,
        'cantidad_base' => 1, 'costo_unitario' => 120, 'costo_total' => 120,
    ]);
    app(Kardex::class)->registrarIngreso($compra);

    cambiarExtintor($this->unidad, $vencido, null, ['vence_el' => '2027-12-01'])->assertSessionHasNoErrors()->assertRedirect();

    $nuevo = PiezaEquipamiento::query()->where('vehiculo_id', $this->unidad->id)->sole();

    expect($nuevo->id)->not->toBe($vencido->id)
        ->and($nuevo->vence_el->toDateString())->toBe('2027-12-01')
        ->and($vencido->refresh()->en_almacen)->toBe(EstadoPiezaEnAlmacen::PorRecargar)
        ->and(filaDe($this->unidad, 'Extintor')['asignado'])->toBe(1)
        ->and((float) articuloDe('Extintor')->stock)->toBe(1.0);
});

it('sends what waits to be recharged to a supplier and receives it back with its new date', function (): void {
    $vencido = extintorDe($this->unidad, '2026-11-02');
    $listo = extintorListo($this->otra, '2026-12-20');

    // Mientras sigue en la unidad, el almacén ve que hay que cambiarlo.
    actingAs(actorConRol('admin'))
        ->get(route('almacen.recargas.index'))
        ->assertInertia(fn ($page) => $page
            ->has('por_cambiar', 1)
            ->where('por_cambiar.0.codigo', $vencido->codigo)
            ->where('por_cambiar.0.placa', 'VEP-897')
            ->where('por_cambiar.0.vencido', true)
        );

    cambiarExtintor($this->unidad, $vencido, $listo)->assertSessionHasNoErrors()->assertRedirect();

    actingAs(actorConRol('admin'))
        ->get(route('almacen.recargas.index'))
        ->assertInertia(fn ($page) => $page
            ->component('almacen/recargas/index')
            // El que entró vence este mes: es el próximo cambio.
            ->where('por_cambiar.0.codigo', $listo->codigo)
            ->where('por_cambiar.0.vencido', false)
            ->has('por_recargar', 1)
            ->where('por_recargar.0.codigo', $vencido->codigo)
            ->where('por_recargar.0.vino_de', 'VEP-897')
            ->where('por_recargar.0.vence_el', '2026-11-02')
            ->where('listas', [])
            ->where('en_recarga', [])
        );

    enviarARecargar([$vencido->id])->assertSessionHasNoErrors()->assertRedirect();

    $envio = RecargaEquipamiento::query()->sole();

    expect($vencido->refresh()->en_almacen)->toBe(EstadoPiezaEnAlmacen::EnRecarga)
        ->and($envio->proveedor)->toBe('Extintores del Sur')
        ->and($envio->piezas()->sole()->vencia_el->toDateString())->toBe('2026-11-02')
        ->and(app(RecargasDeEquipamiento::class)->noDisponibles())->toBe([articuloDe('Extintor')->id => ['por_recargar' => 0, 'en_recarga' => 1]]);

    // No se manda dos veces, ni vuelve sin su fecha nueva.
    enviarARecargar([$vencido->id])->assertSessionHasErrors('piezas');

    $recibir = fn (array $datos) => actingAs(actorConRol('admin'))->post(route('almacen.recargas.recibir', $envio), ['fecha' => '2026-12-05', ...$datos]);

    $recibir(['vencimientos' => []])->assertSessionHasErrors('vencimientos');
    $recibir(['vencimientos' => [$vencido->id => '2026-12-01']])->assertSessionHasErrors("vencimientos.{$vencido->id}");
    $recibir(['vencimientos' => [$vencido->id => '2027-12-05'], 'costo' => 45])->assertSessionHasNoErrors()->assertRedirect();

    expect($vencido->refresh()->en_almacen)->toBe(EstadoPiezaEnAlmacen::Lista)
        ->and($vencido->vence_el->toDateString())->toBe('2027-12-05')
        ->and($envio->refresh()->estaRecibida())->toBeTrue()
        ->and((float) $envio->costo)->toBe(45.0)
        ->and($envio->piezas()->sole()->vence_el->toDateString())->toBe('2027-12-05')
        ->and(app(RecargasDeEquipamiento::class)->noDisponibles())->toBe([]);

    $recibir(['vencimientos' => [$vencido->id => '2027-12-05']])->assertSessionHasErrors('fecha');

    actingAs(actorConRol('admin'))
        ->get(route('almacen.recargas.index'))
        ->assertInertia(fn ($page) => $page
            ->where('listas.0.codigo', $vencido->codigo)
            ->where('en_recarga', [])
            ->where('historial.0.numero', $envio->numero())
            ->where('historial.0.piezas.0.vence_el', '2027-12-05')
        );

    // Recargado, ya se le puede dar a otra unidad.
    $deLaOtra = extintorDe(Vehiculo::factory()->create(), '2026-11-20');

    cambiarExtintor(Vehiculo::query()->findOrFail($deLaOtra->vehiculo_id), $deLaOtra, $vencido)->assertSessionHasNoErrors()->assertRedirect();

    expect($vencido->refresh()->vehiculo_id)->toBe($deLaOtra->vehiculo_id);
});

it('asks for the recharge with the usual expense vale, linked to the shipment', function (): void {
    $vencido = extintorDe($this->unidad, '2026-11-02');
    devolverAlAlmacen($this->unidad, 'Extintor', 1, ['pieza_equipamiento_id' => $vencido->id, 'para_recargar' => true])
        ->assertSessionHasNoErrors()->assertRedirect();

    expect($vencido->refresh()->en_almacen)->toBe(EstadoPiezaEnAlmacen::PorRecargar);

    enviarARecargar([$vencido->id])->assertSessionHasNoErrors()->assertRedirect();
    $envio = RecargaEquipamiento::query()->sole();

    actingAs(actorConRol('operaciones'))
        ->post(route('gastos.store'), [
            'recarga_equipamiento_id' => $envio->id,
            'categoria_gasto_id' => CategoriaGasto::query()->where('activa', true)->orderBy('id')->value('id'),
            'concepto' => "Recarga de 1 extintor ({$envio->numero()})",
            'motivo' => "Recarga de {$vencido->codigo}, enviado el 05/12/2026.",
            'monto' => 45,
            'beneficiario' => 'Extintores del Sur',
        ])
        ->assertSessionHasNoErrors();

    $vale = ValeGasto::query()->sole();

    expect($envio->refresh()->vale_gasto_id)->toBe($vale->id);

    actingAs(actorConRol('admin'))
        ->get(route('almacen.recargas.index'))
        ->assertInertia(fn ($page) => $page
            ->where('en_recarga.0.vale.numero', $vale->numero())
            ->where('en_recarga.0.vale.situacion', $vale->situacion())
            ->where('puedePedirVale', true)
        );

    // Con el vale pedido, el envío ya no se deshace.
    actingAs(actorConRol('admin'))->delete(route('almacen.recargas.destroy', $envio))->assertRedirect();

    expect(RecargaEquipamiento::query()->count())->toBe(1)
        ->and($vencido->refresh()->en_almacen)->toBe(EstadoPiezaEnAlmacen::EnRecarga);
});

it('undoes a shipment registered by mistake', function (): void {
    $vencido = extintorDe($this->unidad, '2026-11-02');
    devolverAlAlmacen($this->unidad, 'Extintor', 1, ['pieza_equipamiento_id' => $vencido->id, 'para_recargar' => true])
        ->assertSessionHasNoErrors()->assertRedirect();
    enviarARecargar([$vencido->id])->assertSessionHasNoErrors()->assertRedirect();

    actingAs(actorConRol('admin'))->delete(route('almacen.recargas.destroy', RecargaEquipamiento::query()->sole()))->assertRedirect();

    expect(RecargaEquipamiento::query()->count())->toBe(0)
        ->and($vencido->refresh()->en_almacen)->toBe(EstadoPiezaEnAlmacen::PorRecargar);
});

it('notes the recharge of an extinguisher that never left its unit', function (): void {
    $pieza = extintorDe($this->unidad, '2026-11-02');

    $anotar = fn (array $datos) => actingAs(deTaller())->post(route('mantenimiento.equipamiento.piezas.recargas.store', $pieza), [
        'proveedor' => 'Extintores del Sur', 'fecha' => '2026-12-04', 'vence_el' => '2027-12-04', ...$datos,
    ]);

    $anotar(['vence_el' => '2026-12-01'])->assertSessionHasErrors('vence_el');
    $anotar(['costo' => 40])->assertSessionHasNoErrors()->assertRedirect();

    $recarga = RecargaEquipamiento::query()->sole();

    expect($pieza->refresh()->vence_el->toDateString())->toBe('2027-12-04')
        ->and($pieza->vehiculo_id)->toBe($this->unidad->id)
        ->and($recarga->estaRecibida())->toBeTrue()
        ->and($recarga->piezas()->sole()->vehiculo_id)->toBe($this->unidad->id)
        ->and(filaDe($this->unidad, 'Extintor')['vencido'])->toBeFalse();
});

it('only lets whoever runs the warehouse send and receive recharges', function (): void {
    $vencido = extintorDe($this->unidad, '2026-11-02');

    actingAs(actorConRol('abastecimiento'))
        ->post(route('mantenimiento.equipamiento.cambios.store', $this->unidad), ['pieza_sale_id' => $vencido->id, 'fecha' => '2026-12-05'])
        ->assertForbidden();

    devolverAlAlmacen($this->unidad, 'Extintor', 1, ['pieza_equipamiento_id' => $vencido->id, 'para_recargar' => true])
        ->assertSessionHasNoErrors()->assertRedirect();

    actingAs(actorConRol('abastecimiento'))
        ->post(route('almacen.recargas.store'), ['piezas' => [$vencido->id], 'proveedor' => 'Extintores del Sur', 'fecha' => '2026-12-05'])
        ->assertForbidden();

    expect(RecargaEquipamiento::query()->count())->toBe(0);
});
