<?php

namespace App\Services;

use App\Enums\EstadoValeCompra;
use App\Enums\Permiso;
use App\Enums\TipoValeCompra;
use App\Http\Controllers\Almacen\ValeCompraController;
use App\Models\User;
use App\Models\ValeCompra;
use App\Models\ValeGasto;

/**
 * Lo que espera a gerencia, en un solo lugar: los pedidos de compra y los
 * vales de gasto por aprobar, y lo aprobado que falta pagar. Sale según lo
 * que cada quien puede hacer, así el jefe de operaciones solo ve las
 * emergencias que le toca aprobar.
 *
 * @phpstan-type Pendiente array{clave: string, tipo: string, tipo_label: string, numero: string, titulo: string, detalle: string|null, monto: string, pidio: string|null, fecha: string|null, urgente: bool, url: string}
 */
class BandejaDeGerencia
{
    /**
     * Si la persona tiene algo que hacer en la bandeja.
     */
    public function laUsa(User $usuario): bool
    {
        foreach ([Permiso::ComprasAprobar, Permiso::ComprasAprobarEmergencia, Permiso::GastosAprobar, Permiso::ComprasPagar] as $permiso) {
            if ($usuario->checkPermissionTo($permiso)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lo que espera su aprobación, lo más viejo primero.
     *
     * @return list<Pendiente>
     */
    public function porAprobar(User $usuario): array
    {
        $compras = $usuario->checkPermissionTo(Permiso::ComprasAprobar) || $usuario->checkPermissionTo(Permiso::ComprasAprobarEmergencia)
            ? ValeCompra::query()
                ->vigentes()
                ->where('estado', EstadoValeCompra::Solicitado)
                ->when(! $usuario->checkPermissionTo(Permiso::ComprasAprobar), fn ($query) => $query->where('tipo', TipoValeCompra::Emergencia))
                ->with(['proveedor', 'solicitante:id,name'])
                ->get()
                ->map(fn (ValeCompra $vale): array => [
                    'clave' => "compra-{$vale->id}",
                    'tipo' => 'compra',
                    'tipo_label' => 'Pedido de compra',
                    'numero' => $vale->numero(),
                    'titulo' => $vale->proveedor->nombre(),
                    'detalle' => $vale->motivo,
                    'monto' => $vale->moneda->simbolo().' '.number_format((float) $vale->total, 2),
                    'pidio' => $vale->solicitante?->name,
                    'fecha' => $vale->created_at?->toIso8601String(),
                    'urgente' => $vale->tipo === TipoValeCompra::Emergencia,
                    'url' => route('almacen.compras.show', $vale),
                ])
            : collect();

        $gastos = $usuario->checkPermissionTo(Permiso::GastosAprobar)
            ? ValeGasto::query()
                ->vigentes()
                ->where('estado', EstadoValeCompra::Solicitado)
                ->with(['solicitante:id,name', 'vehiculos:id,placa,tipo', 'conductores:id,nombres,apellidos'])
                ->get()
                ->map(fn (ValeGasto $vale): array => [
                    'clave' => "gasto-{$vale->id}",
                    'tipo' => 'gasto',
                    'tipo_label' => 'Vale de gasto',
                    'numero' => $vale->numero(),
                    'titulo' => $vale->concepto,
                    'detalle' => implode(' · ', array_filter([$vale->area->label(), $vale->para()])),
                    'monto' => 'S/ '.number_format((float) $vale->monto, 2),
                    'pidio' => $vale->solicitante?->name,
                    'fecha' => $vale->created_at?->toIso8601String(),
                    'urgente' => false,
                    'url' => route('gastos.show', $vale),
                ])
            : collect();

        return $compras->concat($gastos)->sortBy('fecha')->values()->all();
    }

    /**
     * Lo aprobado que todavía no se pagó.
     *
     * @return list<Pendiente>
     */
    public function porPagar(User $usuario): array
    {
        $compras = $usuario->checkPermissionTo(Permiso::ComprasPagar)
            ? collect(ValeCompraController::porPagar())->map(fn (array $vale): array => [
                'clave' => "compra-{$vale['id']}",
                'tipo' => 'compra',
                'tipo_label' => 'Pedido de compra',
                'numero' => $vale['numero'],
                'titulo' => $vale['proveedor'],
                'detalle' => $vale['forma_pago'].($vale['vence_el'] === null ? '' : ' · vence '.date('d/m/Y', strtotime($vale['vence_el']))),
                'monto' => $vale['simbolo'].' '.number_format($vale['por_pagar'], 2),
                'pidio' => $vale['pidio'],
                'fecha' => $vale['vence_el'],
                'urgente' => $vale['vencido'],
                'url' => route('almacen.compras.show', $vale['id']),
            ])
            : collect();

        $gastos = $usuario->checkPermissionTo(Permiso::GastosAprobar)
            ? ValeGasto::query()
                ->porPagar()
                ->with(['solicitante:id,name', 'vehiculos:id,placa,tipo', 'conductores:id,nombres,apellidos'])
                ->orderBy('aprobado_at')
                ->get()
                ->map(fn (ValeGasto $vale): array => [
                    'clave' => "gasto-{$vale->id}",
                    'tipo' => 'gasto',
                    'tipo_label' => 'Vale de gasto',
                    'numero' => $vale->numero(),
                    'titulo' => $vale->concepto,
                    'detalle' => "Se le paga a {$vale->beneficiario}",
                    'monto' => 'S/ '.number_format((float) $vale->monto, 2),
                    'pidio' => $vale->solicitante?->name,
                    'fecha' => $vale->aprobado_at?->toIso8601String(),
                    'urgente' => false,
                    'url' => route('gastos.show', $vale),
                ])
            : collect();

        return $compras->concat($gastos)->values()->all();
    }

    /**
     * Cuántas cosas esperan su aprobación: el número del menú.
     */
    public function cuenta(User $usuario): int
    {
        if (! $this->laUsa($usuario)) {
            return 0;
        }

        return count($this->porAprobar($usuario));
    }
}
