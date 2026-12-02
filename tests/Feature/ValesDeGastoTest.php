<?php

use App\Enums\AreaGasto;
use App\Enums\EstadoValeCompra;
use App\Enums\TipoAlerta;
use App\Enums\TipoVehiculo;
use App\Models\CategoriaGasto;
use App\Models\Conductor;
use App\Models\User;
use App\Models\ValeGasto;
use App\Models\Vehiculo;
use App\Notifications\Alerta;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/*
 * Los vales de gasto: cualquier área pide plata para algo que no pasa por el
 * almacén, diciendo su área, la categoría y para qué; gerencia aprueba todo.
 */
beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');

    $this->operaciones = actorConRol('operaciones');
    $this->rrhh = actorConRol('rrhh');
    $this->gerencia = actorConRol('gerencia');
    $this->contador = actorConRol('contador');
    $this->peajes = CategoriaGasto::query()->where('nombre', 'Peajes')->firstOrFail();
});

/** Un vale de S/ 85 en peajes, pedido por quien se indique. */
function valePedidoPor(User $quien, array $extra = []): ValeGasto
{
    actingAs($quien)
        ->post(route('gastos.store'), [
            'categoria_gasto_id' => CategoriaGasto::query()->where('nombre', 'Peajes')->value('id'),
            'concepto' => 'Peajes de la ruta a Arequipa',
            'motivo' => 'El conductor salió sin saldo en el telepeaje.',
            'monto' => 85,
            'beneficiario' => 'Conductor Juan Pérez',
            ...$extra,
        ])
        ->assertSessionHasNoErrors();

    return ValeGasto::query()->latest('id')->firstOrFail();
}

it('lets every area request a vale, tagged with its area', function (string $rol, AreaGasto $area): void {
    $vale = valePedidoPor(actorConRol($rol));

    expect($vale->area)->toBe($area)
        ->and($vale->estado)->toBe(EstadoValeCompra::Solicitado)
        ->and($vale->categoria->nombre)->toBe('Peajes')
        ->and((float) $vale->monto)->toBe(85.0)
        ->and($vale->numero())->toStartWith('VG-');
})->with([
    'operaciones' => ['operaciones', AreaGasto::Operaciones],
    'abastecimiento' => ['abastecimiento', AreaGasto::Abastecimiento],
    'facturación' => ['facturacion', AreaGasto::Facturacion],
    'rrhh' => ['rrhh', AreaGasto::Rrhh],
    'seguridad y salud ocupacional' => ['sso', AreaGasto::Sso],
    'centro de control' => ['centro_control', AreaGasto::CentroControl],
    'ti' => ['ti', AreaGasto::Ti],
    // El administrador es Programación.
    'programación' => ['admin', AreaGasto::Programacion],
]);

it('keeps the unit, a corrected area and the supporting files', function (): void {
    $unidad = Vehiculo::factory()->create();

    $vale = valePedidoPor($this->operaciones, [
        'area' => AreaGasto::Ti->value,
        'vehiculo_id' => $unidad->id,
        'sustento' => [UploadedFile::fake()->image('cotizacion.jpg', 600, 800)],
    ]);

    expect($vale->area)->toBe(AreaGasto::Ti)
        ->and($vale->vehiculo_id)->toBe($unidad->id)
        ->and($vale->getMedia('sustento'))->toHaveCount(1);

    $archivo = $vale->getFirstMedia('sustento');

    actingAs($this->operaciones)->get(route('gastos.archivo', [$vale, $archivo]))->assertSuccessful();
    actingAs($this->rrhh)->get(route('gastos.archivo', [$vale, $archivo]))->assertForbidden();
});

it('requires what the vale is for', function (): void {
    actingAs($this->operaciones)
        ->post(route('gastos.store'), ['monto' => 0])
        ->assertSessionHasErrors(['categoria_gasto_id', 'concepto', 'motivo', 'monto', 'beneficiario']);
});

it('does not offer an inactive category', function (): void {
    $inactiva = CategoriaGasto::factory()->create(['activa' => false]);

    actingAs($this->operaciones)
        ->post(route('gastos.store'), [
            'categoria_gasto_id' => $inactiva->id,
            'concepto' => 'Algo',
            'motivo' => 'Para probar',
            'monto' => 10,
            'beneficiario' => 'Alguien',
        ])
        ->assertSessionHasErrors('categoria_gasto_id');
});

it('says what the expense is for: a truck, a trailer or a driver, never two at once', function (): void {
    $tracto = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Tracto, 'placa' => 'VEP-897']);
    $carreta = Vehiculo::factory()->create(['tipo' => TipoVehiculo::Carreta, 'placa' => 'BCX-988']);
    $conductor = Conductor::factory()->create(['nombres' => 'Juan', 'apellidos' => 'Pérez Quispe']);

    expect(valePedidoPor($this->operaciones, ['vehiculo_id' => $tracto->id])->para())->toBe('Tracto VEP-897')
        ->and(valePedidoPor($this->operaciones, ['vehiculo_id' => $carreta->id])->para())->toBe('Carreta BCX-988')
        ->and(valePedidoPor($this->operaciones, ['conductor_id' => $conductor->id])->para())->toBe('Conductor Juan Pérez Quispe')
        ->and(valePedidoPor($this->operaciones)->para())->toBeNull();

    actingAs($this->operaciones)
        ->post(route('gastos.store'), [
            'categoria_gasto_id' => CategoriaGasto::query()->where('nombre', 'Peajes')->value('id'),
            'concepto' => 'Peajes', 'motivo' => 'De la unidad y del conductor a la vez', 'monto' => 10, 'beneficiario' => 'Peaje',
            'vehiculo_id' => $tracto->id, 'conductor_id' => $conductor->id,
        ])
        ->assertSessionHasErrors('conductor_id');

    $delConductor = ValeGasto::query()->whereNotNull('conductor_id')->sole();

    actingAs($this->gerencia)->get(route('gastos.show', $delConductor))
        ->assertInertia(fn (Assert $page) => $page->where('vale.para', 'Conductor Juan Pérez Quispe'));

    actingAs($this->operaciones)->get(route('gastos.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('vehiculos', fn ($vehiculos): bool => collect($vehiculos)->pluck('tipo', 'placa')->all() === ['BCX-988' => 'carreta', 'VEP-897' => 'tracto'])
            ->where('conductores.0.nombre', 'Juan Pérez Quispe'));
});

it('shows each requester only their own vales, and everything to gerencia', function (): void {
    $deOperaciones = valePedidoPor($this->operaciones);
    $deRrhh = valePedidoPor($this->rrhh);

    actingAs($this->operaciones)->get(route('gastos.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('gastos/index')
            ->has('vales.data', 1)
            ->where('vales.data.0.id', $deOperaciones->id)
            ->where('veTodos', false)
            ->where('todasLasCategorias', null));

    actingAs($this->operaciones)->get(route('gastos.show', $deRrhh))->assertForbidden();

    actingAs($this->gerencia)->get(route('gastos.index'))
        ->assertInertia(fn (Assert $page) => $page->has('vales.data', 2)->where('veTodos', true)->where('porAprobar', 2));
    actingAs($this->gerencia)->get(route('gastos.show', $deRrhh))->assertSuccessful();

    // Facturación cobra; gastar es de gerencia: no ve los vales de las demás.
    actingAs($this->contador)->get(route('gastos.index'))
        ->assertInertia(fn (Assert $page) => $page->has('vales.data', 0)->where('veTodos', false));
    actingAs($this->contador)->get(route('gastos.show', $deRrhh))->assertForbidden();

    actingAs($this->gerencia)->get(route('gastos.index', ['area' => 'rrhh']))
        ->assertInertia(fn (Assert $page) => $page->has('vales.data', 1)->where('vales.data.0.id', $deRrhh->id));
});

it('keeps the mechanic out', function (): void {
    actingAs(actorConRol('mecanico'))->get(route('gastos.index'))->assertForbidden();
});

it('tells gerencia there is a vale to approve and the requester when it is resolved', function (): void {
    Notification::fake();

    $vale = valePedidoPor($this->operaciones);

    Notification::assertSentTo(
        $this->gerencia,
        Alerta::class,
        fn (Alerta $alerta): bool => $alerta->tipo === TipoAlerta::ValeGastoPorAprobar
            && str_contains($alerta->titulo, $vale->numero())
            && str_contains($alerta->titulo, '85.00')
            && $alerta->url === route('gastos.show', $vale),
    );
    Notification::assertNotSentTo($this->operaciones, Alerta::class);

    actingAs($this->gerencia)->post(route('gastos.aprobar', $vale))->assertSessionHasNoErrors();

    Notification::assertSentTo($this->operaciones, Alerta::class, fn (Alerta $alerta): bool => $alerta->tipo === TipoAlerta::ValeGastoResuelto);
    // Solo a quien lo pidió, no a toda su área ni a las demás.
    Notification::assertNotSentTo($this->rrhh, Alerta::class);
});

it('only lets gerencia approve, and never the requester', function (): void {
    $vale = valePedidoPor($this->operaciones);

    actingAs($this->operaciones)->post(route('gastos.aprobar', $vale))->assertForbidden();
    actingAs($this->contador)->post(route('gastos.aprobar', $vale))->assertForbidden();

    actingAs($this->gerencia)->post(route('gastos.aprobar', $vale))->assertSessionHasNoErrors();

    $vale->refresh();

    expect($vale->estado)->toBe(EstadoValeCompra::Aprobado)
        ->and($vale->aprobado_por)->toBe($this->gerencia->id)
        ->and($vale->aprobado_at)->not->toBeNull();

    // Ya resuelto no se vuelve a aprobar ni se rechaza.
    actingAs($this->gerencia)->post(route('gastos.rechazar', $vale), ['motivo' => 'Ya no va'])->assertForbidden();

    // El admin pide y también aprueba, pero no lo suyo.
    $admin = actorConRol('admin');
    $propio = valePedidoPor($admin);

    actingAs($admin)->post(route('gastos.aprobar', $propio))->assertSessionHasErrors('aprobacion');
    expect($propio->refresh()->estado)->toBe(EstadoValeCompra::Solicitado);
});

it('rejects with a reason', function (): void {
    $vale = valePedidoPor($this->operaciones);

    actingAs($this->gerencia)->post(route('gastos.rechazar', $vale), ['motivo' => ''])->assertSessionHasErrors('motivo');

    actingAs($this->gerencia)->post(route('gastos.rechazar', $vale), ['motivo' => 'Ese peaje lo cubre el viático.'])
        ->assertSessionHasNoErrors();

    $vale->refresh();

    expect($vale->estado)->toBe(EstadoValeCompra::Rechazado)
        ->and($vale->motivo_rechazo)->toBe('Ese peaje lo cubre el viático.')
        ->and($vale->rechazado_por)->toBe($this->gerencia->id);
});

it('lets the requester withdraw a pending vale, and only gerencia annul an approved one', function (): void {
    $pendiente = valePedidoPor($this->operaciones);

    actingAs($this->rrhh)->post(route('gastos.anular', $pendiente), ['motivo' => 'No es mío'])->assertForbidden();
    actingAs($this->operaciones)->post(route('gastos.anular', $pendiente), ['motivo' => 'Me equivoqué de monto'])
        ->assertSessionHasNoErrors();

    expect($pendiente->refresh()->estaAnulado())->toBeTrue();

    // Anulado ya no se aprueba.
    actingAs($this->gerencia)->post(route('gastos.aprobar', $pendiente))->assertForbidden();

    $aprobado = ValeGasto::factory()->aprobado()->create(['solicitado_por' => $this->operaciones->id]);

    actingAs($this->operaciones)->post(route('gastos.anular', $aprobado), ['motivo' => 'Ya no hace falta'])->assertForbidden();
    actingAs($this->gerencia)->post(route('gastos.anular', $aprobado), ['motivo' => 'Ya no hace falta'])->assertSessionHasNoErrors();

    expect($aprobado->refresh()->motivo_anulacion)->toBe('Ya no hace falta');
});

it('lets only gerencia manage the categories', function (): void {
    actingAs($this->contador)->post(route('gastos.categorias.store'), ['nombre' => 'Capacitaciones'])->assertForbidden();

    actingAs($this->gerencia)->post(route('gastos.categorias.store'), ['nombre' => 'Capacitaciones'])->assertSessionHasNoErrors();
    actingAs($this->gerencia)->post(route('gastos.categorias.store'), ['nombre' => 'Peajes'])->assertSessionHasErrors('nombre');

    // Desactivarla la saca del formulario, pero sigue en la lista de gerencia.
    actingAs($this->gerencia)->put(route('gastos.categorias.update', $this->peajes), ['nombre' => 'Peajes y telepeaje', 'activa' => false])
        ->assertSessionHasNoErrors();

    expect($this->peajes->refresh())->nombre->toBe('Peajes y telepeaje')->activa->toBeFalse();

    actingAs($this->gerencia)->get(route('gastos.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('categorias', fn ($categorias) => collect($categorias)->pluck('nombre')->doesntContain('Peajes y telepeaje'))
            ->where('todasLasCategorias', fn ($categorias) => collect($categorias)->pluck('nombre')->contains('Peajes y telepeaje')));
});
