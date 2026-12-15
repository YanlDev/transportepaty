<?php

use App\Enums\EstadoValeCompra;
use App\Models\Articulo;
use App\Models\CategoriaGasto;
use App\Models\CuentaBancaria;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\ValeCompra;
use App\Models\ValeGasto;
use App\Services\FirmaDeVales;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/*
 * Corregir un vale de gasto y anotar la rebaja que da el proveedor después
 * de aprobado (cotizó 500, cobra 490), en vales de gasto y pedidos de compra.
 */
beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');

    config(['transpaty.compras.clave_firma' => app(FirmaDeVales::class)->generarClaves()['privada']]);

    $this->operaciones = actorConRol('operaciones');
    $this->rrhh = actorConRol('rrhh');
    $this->gerencia = actorConRol('gerencia');
});

/** Un vale de gasto de S/ 500 pedido por quien se indique. */
function valeDe500(User $quien, array $extra = []): ValeGasto
{
    actingAs($quien)
        ->post(route('gastos.store'), [...datosDeValeDe500(), ...$extra])
        ->assertSessionHasNoErrors();

    return ValeGasto::query()->latest('id')->firstOrFail();
}

/**
 * @return array<string, mixed>
 */
function datosDeValeDe500(array $extra = []): array
{
    return [
        'categoria_gasto_id' => CategoriaGasto::query()->where('nombre', 'Peajes')->value('id'),
        'concepto' => 'Reparación de la cámara',
        'motivo' => 'Se malogró la cámara del tracto.',
        'monto' => 500,
        'beneficiario' => 'Taller Juan Pérez',
        ...$extra,
    ];
}

/** Un pedido de compra de S/ 500, aprobado por gerencia. */
function pedidoAprobadoDe500(User $pide, User $aprueba): ValeCompra
{
    actingAs($pide)
        ->post(route('almacen.compras.store'), [
            'tipo' => 'normal',
            'proveedor_id' => Proveedor::factory()->create()->id,
            'moneda' => 'PEN',
            'motivo' => 'Reposición de filtros',
            'sustento_precio' => 'Cotización del proveedor.',
            'detalles' => [['es_servicio' => false, 'articulo_id' => Articulo::factory()->create()->id, 'cantidad' => 5, 'precio_unitario' => 100]],
        ])
        ->assertSessionHasNoErrors();

    $pedido = ValeCompra::query()->latest('id')->firstOrFail();
    actingAs($aprueba)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();

    return $pedido->refresh();
}

it('lets the requester correct a pending vale, keeping it pending', function (): void {
    $vale = valeDe500($this->operaciones);

    actingAs($this->operaciones)
        ->get(route('gastos.show', $vale))
        ->assertInertia(fn (Assert $page) => $page
            ->where('puede.corregir', true)
            ->where('puede.rebajar', false)
            ->where('correccion.valores.monto', '500.00')
            ->where('correccion.vuelveAAprobacion', false));

    actingAs($this->operaciones)
        ->post(route('gastos.corregir', $vale), datosDeValeDe500([
            'monto' => 450,
            'concepto' => 'Reparación de la cámara y el cableado',
            'sustento' => [UploadedFile::fake()->image('cotizacion.jpg', 600, 800)],
        ]))
        ->assertSessionHasNoErrors();

    $vale->refresh();

    expect((float) $vale->monto)->toBe(450.0)
        ->and($vale->concepto)->toBe('Reparación de la cámara y el cableado')
        ->and($vale->estado)->toBe(EstadoValeCompra::Solicitado)
        ->and($vale->getMedia('sustento'))->toHaveCount(1);
});

it('sends an approved vale back to approval when the requester corrects it, but not when gerencia does', function (): void {
    $vale = valeDe500($this->operaciones);
    actingAs($this->gerencia)->post(route('gastos.aprobar', $vale))->assertSessionHasNoErrors();

    actingAs($this->gerencia)
        ->post(route('gastos.corregir', $vale), datosDeValeDe500(['beneficiario' => 'Taller Pérez SAC']))
        ->assertSessionHasNoErrors();

    expect($vale->refresh()->estado)->toBe(EstadoValeCompra::Aprobado);

    actingAs($this->operaciones)
        ->post(route('gastos.corregir', $vale), datosDeValeDe500(['monto' => 600]))
        ->assertSessionHasNoErrors();

    $vale->refresh();

    expect($vale->estado)->toBe(EstadoValeCompra::Solicitado)
        ->and($vale->aprobado_por)->toBeNull()
        ->and((float) $vale->monto)->toBe(600.0);
});

it('does not let someone else correct the vale, nor anyone once it is paid', function (): void {
    $vale = valeDe500($this->operaciones);

    actingAs($this->rrhh)->post(route('gastos.corregir', $vale), datosDeValeDe500())->assertForbidden();

    actingAs($this->gerencia)->post(route('gastos.aprobar', $vale));
    actingAs($this->gerencia)->post(route('gastos.pagar', $vale), ['fecha' => now()->toDateString(), 'medio' => 'efectivo'])->assertSessionHasNoErrors();

    actingAs($this->operaciones)->post(route('gastos.corregir', $vale), datosDeValeDe500())->assertForbidden();
    actingAs($this->gerencia)->post(route('gastos.corregir', $vale), datosDeValeDe500())->assertForbidden();
    actingAs($this->gerencia)->post(route('gastos.rebajar', $vale), ['monto' => 490, 'motivo' => 'Aceptó por teléfono'])->assertForbidden();
});

it('records the agreed discount on an approved vale, keeping what was quoted', function (): void {
    $vale = valeDe500($this->operaciones);

    // Sin aprobar todavía, se corrige; la rebaja es para lo ya aprobado.
    actingAs($this->operaciones)->post(route('gastos.rebajar', $vale), ['monto' => 490, 'motivo' => 'Aceptó por teléfono'])->assertForbidden();

    actingAs($this->gerencia)->post(route('gastos.aprobar', $vale));

    actingAs($this->operaciones)->post(route('gastos.rebajar', $vale), ['monto' => 520, 'motivo' => 'Aceptó por teléfono'])->assertSessionHasErrors('monto');
    actingAs($this->operaciones)->post(route('gastos.rebajar', $vale), ['monto' => 490])->assertSessionHasErrors('motivo');

    actingAs($this->operaciones)
        ->post(route('gastos.rebajar', $vale), ['monto' => 490, 'motivo' => 'Aceptó por teléfono dejarlo en 490'])
        ->assertSessionHasNoErrors();

    $vale->refresh();

    expect((float) $vale->monto)->toBe(490.0)
        ->and((float) $vale->monto_cotizado)->toBe(500.0)
        ->and($vale->rebajado_por)->toBe($this->operaciones->id)
        ->and($vale->estado)->toBe(EstadoValeCompra::Aprobado);

    // Una segunda rebaja conserva lo cotizado al inicio.
    actingAs($this->gerencia)->post(route('gastos.rebajar', $vale), ['monto' => 480, 'motivo' => 'Otra rebaja más'])->assertSessionHasNoErrors();

    expect((float) $vale->refresh()->monto_cotizado)->toBe(500.0);

    actingAs($this->gerencia)
        ->get(route('gastos.show', $vale))
        ->assertInertia(fn (Assert $page) => $page
            ->where('vale.monto', 480)
            ->where('vale.rebaja.cotizado', 500)
            ->where('vale.rebaja.motivo', 'Otra rebaja más'));

    // Corregir con otro monto deja ese como el que vale, sin rebaja.
    actingAs($this->gerencia)->post(route('gastos.corregir', $vale), datosDeValeDe500(['monto' => 470]))->assertSessionHasNoErrors();

    expect($vale->refresh()->monto_cotizado)->toBeNull()
        ->and($vale->motivo_rebaja)->toBeNull();
});

it('lowers what is owed on an approved order, keeping its lines and its signature', function (): void {
    $pedido = pedidoAprobadoDe500(actorConRol('almacen'), $this->gerencia);
    $firma = app(FirmaDeVales::class);

    expect($firma->esAutentico($pedido))->toBeTrue();

    actingAs($this->gerencia)->post(route('almacen.compras.rebajar', $pedido), ['monto' => 500, 'motivo' => 'Aceptó por teléfono'])->assertSessionHasErrors('monto');
    actingAs($this->gerencia)->post(route('almacen.compras.rebajar', $pedido), ['monto' => 490, 'motivo' => 'Aceptó por teléfono'])->assertSessionHasNoErrors();

    $pedido->refresh();

    expect((float) $pedido->total)->toBe(490.0)
        ->and((float) $pedido->total_cotizado)->toBe(500.0)
        ->and($pedido->porPagar())->toBe(490.0)
        ->and($pedido->saldo())->toBe(500.0)
        ->and($pedido->estado)->toBe(EstadoValeCompra::Aprobado)
        ->and($firma->esAutentico($pedido))->toBeTrue();

    actingAs($this->gerencia)
        ->get(route('almacen.compras.show', $pedido))
        ->assertInertia(fn (Assert $page) => $page
            ->where('vale.rebaja.cotizado', 500)
            ->where('puede.rebajar', true));

    // Se paga lo acordado y el pedido queda sin deuda.
    actingAs($this->gerencia)->post(route('almacen.compras.pagos.store', $pedido), [
        'fecha' => now()->toDateString(), 'monto' => 490, 'medio' => 'transferencia', 'cuenta_bancaria_id' => CuentaBancaria::factory()->create()->id,
        'numero_operacion' => '00458712', 'voucher' => UploadedFile::fake()->image('voucher.jpg', 600, 800),
    ])->assertSessionHasNoErrors();

    expect($pedido->refresh()->porPagar())->toBe(0.0);

    actingAs($this->gerencia)->post(route('almacen.compras.rebajar', $pedido), ['monto' => 480, 'motivo' => 'Otra rebaja más'])->assertForbidden();
});

it('does not lower an order below what was already paid', function (): void {
    $pedido = pedidoAprobadoDe500(actorConRol('almacen'), $this->gerencia);

    actingAs($this->gerencia)->post(route('almacen.compras.pagos.store', $pedido), [
        'fecha' => now()->toDateString(), 'monto' => 300, 'medio' => 'transferencia', 'cuenta_bancaria_id' => CuentaBancaria::factory()->create()->id,
        'numero_operacion' => '00458712', 'voucher' => UploadedFile::fake()->image('voucher.jpg', 600, 800),
    ])->assertSessionHasNoErrors();

    actingAs($this->gerencia)->post(route('almacen.compras.rebajar', $pedido), ['monto' => 250, 'motivo' => 'Aceptó por teléfono'])->assertSessionHasErrors('monto');
    actingAs($this->gerencia)->post(route('almacen.compras.rebajar', $pedido), ['monto' => 450, 'motivo' => 'Aceptó por teléfono'])->assertSessionHasNoErrors();

    expect($pedido->refresh()->porPagar())->toBe(150.0);
});
