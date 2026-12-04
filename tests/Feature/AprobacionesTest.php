<?php

use App\Enums\EstadoValeCompra;
use App\Models\ValeCompra;
use App\Models\ValeGasto;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/*
 * La bandeja de gerencia: los pedidos de compra y los vales de gasto que
 * esperan aprobación o pago, en un solo lugar.
 */
it('shows gerencia what waits for approval and what is approved but not paid, purchases and expense vouchers together', function (string $rol): void {
    $gerente = actorConRol($rol);
    $pedido = ValeCompra::factory()->create(['estado' => EstadoValeCompra::Solicitado, 'total' => 400, 'created_at' => now()->subDays(2)]);
    $vale = ValeGasto::factory()->create(['estado' => EstadoValeCompra::Solicitado, 'concepto' => 'Cámaras del patio', 'monto' => 850]);
    $porPagar = ValeGasto::factory()->create([
        'estado' => EstadoValeCompra::Aprobado, 'aprobado_at' => now(), 'aprobado_por' => $gerente->id, 'concepto' => 'Curso de manejo', 'monto' => 300,
    ]);
    // Lo ya pagado, lo rechazado y lo anulado no esperan a nadie.
    ValeGasto::factory()->create(['estado' => EstadoValeCompra::Aprobado, 'aprobado_at' => now(), 'pagado_at' => now()]);
    ValeGasto::factory()->create(['estado' => EstadoValeCompra::Rechazado]);

    actingAs($gerente)
        ->get(route('aprobaciones.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('aprobaciones/index')
            ->has('porAprobar', 2)
            // Lo más viejo primero.
            ->where('porAprobar.0.numero', $pedido->numero())
            ->where('porAprobar.0.tipo', 'compra')
            ->where('porAprobar.0.url', route('almacen.compras.show', $pedido))
            ->where('porAprobar.1.numero', $vale->numero())
            ->where('porAprobar.1.titulo', 'Cámaras del patio')
            ->where('porAprobar.1.monto', 'S/ 850.00')
            ->where('porPagar', fn ($filas): bool => collect($filas)->pluck('numero')->contains($porPagar->numero())
                && ! collect($filas)->pluck('numero')->contains($vale->numero())));

    // El número del menú es lo que espera su aprobación.
    actingAs($gerente)
        ->get(route('aprobaciones.index'))
        ->assertInertia(fn (Assert $page) => $page->where('pendientesMenu.aprobaciones', 2));
})->with(['gerencia', 'asistente_gerencia']);

it('keeps the tray away from who neither approves nor pays', function (string $rol): void {
    actingAs(actorConRol($rol))->get(route('aprobaciones.index'))->assertForbidden();
})->with(['facturacion', 'abastecimiento', 'ti', 'mecanico']);

it('shows the head of operaciones only the emergencies it may approve', function (): void {
    ValeCompra::factory()->create(['estado' => EstadoValeCompra::Solicitado, 'tipo' => 'normal']);
    $emergencia = ValeCompra::factory()->create(['estado' => EstadoValeCompra::Solicitado, 'tipo' => 'emergencia']);
    ValeGasto::factory()->create(['estado' => EstadoValeCompra::Solicitado]);

    actingAs(actorConRol('operaciones'))
        ->get(route('aprobaciones.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('porAprobar', 1)
            ->where('porAprobar.0.numero', $emergencia->numero())
            ->where('porAprobar.0.urgente', true)
            ->has('porPagar', 0));
});

it('tells who asked for an approved purchase that is still to be paid', function (): void {
    $pedido = ValeCompra::factory()->create(['estado' => EstadoValeCompra::Aprobado, 'aprobado_at' => now(), 'total' => 995]);

    actingAs(actorConRol('gerencia'))
        ->get(route('aprobaciones.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('porPagar', 1)
            ->where('porPagar.0.numero', $pedido->numero())
            ->where('porPagar.0.pidio', $pedido->solicitante->name));
});
