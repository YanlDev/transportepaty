<?php

namespace App\Policies;

use App\Enums\EstadoValeCompra;
use App\Enums\Permiso;
use App\Enums\TipoValeCompra;
use App\Models\User;
use App\Models\ValeCompra;

class ValeCompraPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo(Permiso::ComprasVer);
    }

    public function view(User $user, ValeCompra $vale): bool
    {
        return $user->checkPermissionTo(Permiso::ComprasVer);
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo(Permiso::ComprasSolicitar);
    }

    /**
     * Corregir un pedido lo devuelve a aprobación. Ya usado no se corrige.
     */
    public function update(User $user, ValeCompra $vale): bool
    {
        return ! $vale->estaAnulado()
            && $vale->recibido() <= 0
            // Con pagos anotados no se corrige: primero se anulan los pagos.
            && $vale->pagado() <= 0
            && $user->checkPermissionTo(Permiso::ComprasSolicitar);
    }

    /**
     * Las compras las aprueba gerencia; las de emergencia en ruta, también
     * el jefe de operaciones. Sirve igual para rechazar.
     */
    public function aprobar(User $user, ValeCompra $vale): bool
    {
        if ($vale->estaAnulado() || $vale->estado !== EstadoValeCompra::Solicitado) {
            return false;
        }

        return $user->checkPermissionTo(Permiso::ComprasAprobar)
            || ($vale->tipo === TipoValeCompra::Emergencia && $user->checkPermissionTo(Permiso::ComprasAprobarEmergencia));
    }

    /**
     * Las entregas parciales no deberían pasar: solo las ve y las activa
     * quien tiene su permiso.
     */
    public function parciales(User $user, ValeCompra $vale): bool
    {
        return ! $vale->estaAnulado()
            && $vale->estado === EstadoValeCompra::Aprobado
            && $user->checkPermissionTo(Permiso::ComprasParciales);
    }

    public function confirmarServicio(User $user, ValeCompra $vale): bool
    {
        return ! $vale->estaAnulado()
            && $vale->estado === EstadoValeCompra::Aprobado
            && $user->checkPermissionTo(Permiso::ComprasSolicitar);
    }

    /**
     * Anotar un pago al proveedor: solo de un pedido aprobado, y lo anota
     * cualquiera que pague compras, aunque sea quien lo pidió y lo aprobó
     * (gerencia compra sin esperar a nadie).
     */
    public function pagar(User $user, ValeCompra $vale): bool
    {
        return ! $vale->estaAnulado()
            && $vale->estado === EstadoValeCompra::Aprobado
            && $user->checkPermissionTo(Permiso::ComprasPagar);
    }

    /**
     * La rebaja que da el proveedor después de aprobado: baja lo que se le
     * paga, no lo que se aprobó, así que no vuelve a aprobación. La anota
     * quien pide, aprueba o paga compras, mientras quede algo por pagar.
     */
    public function rebajar(User $user, ValeCompra $vale): bool
    {
        return ! $vale->estaAnulado()
            && $vale->estado === EstadoValeCompra::Aprobado
            && $vale->porPagar() > 0
            && ($user->checkPermissionTo(Permiso::ComprasPagar)
                || $user->checkPermissionTo(Permiso::ComprasAprobar)
                || $user->checkPermissionTo(Permiso::ComprasSolicitar));
    }

    /**
     * Con compras ya ingresadas no se anula: primero se anulan los ingresos.
     * Con pagos anotados tampoco: primero se anulan los pagos.
     */
    public function anular(User $user, ValeCompra $vale): bool
    {
        return ! $vale->estaAnulado()
            && $vale->recibido() <= 0
            && $vale->pagado() <= 0
            && $user->checkPermissionTo(Permiso::ComprasAnular);
    }
}
