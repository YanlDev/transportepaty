<?php

namespace App\Policies;

use App\Enums\EstadoValeCompra;
use App\Enums\Permiso;
use App\Models\User;
use App\Models\ValeGasto;

class ValeGastoPolicy
{
    /**
     * Entra quien ve todos los vales y quien pide: este último solo ve los
     * suyos (lo filtra el listado).
     */
    public function viewAny(User $user): bool
    {
        return $this->veTodos($user) || $user->checkPermissionTo(Permiso::GastosSolicitar);
    }

    public function view(User $user, ValeGasto $vale): bool
    {
        return $this->veTodos($user)
            || ($vale->solicitado_por === $user->id && $user->checkPermissionTo(Permiso::GastosSolicitar));
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo(Permiso::GastosSolicitar);
    }

    /**
     * Todos los vales los aprueba gerencia. Sirve igual para rechazar.
     */
    public function aprobar(User $user, ValeGasto $vale): bool
    {
        return ! $vale->estaAnulado()
            && $vale->estado === EstadoValeCompra::Solicitado
            && $user->checkPermissionTo(Permiso::GastosAprobar);
    }

    /**
     * Anotar el pago de un vale aprobado: lo hace quien aprueba (gerencia),
     * que es quien gasta. Una sola vez.
     */
    public function pagar(User $user, ValeGasto $vale): bool
    {
        return ! $vale->estaAnulado()
            && $vale->estado === EstadoValeCompra::Aprobado
            && ! $vale->estaPagado()
            && $user->checkPermissionTo(Permiso::GastosAprobar);
    }

    /**
     * Quien pidió puede retirar su vale mientras nadie lo resolvió; ya
     * aprobado, solo lo anula quien tiene el permiso.
     */
    public function anular(User $user, ValeGasto $vale): bool
    {
        if ($vale->estaAnulado() || $vale->estado === EstadoValeCompra::Rechazado) {
            return false;
        }

        return $user->checkPermissionTo(Permiso::GastosAnular)
            || ($vale->estado === EstadoValeCompra::Solicitado
                && $vale->solicitado_por === $user->id
                && $user->checkPermissionTo(Permiso::GastosSolicitar));
    }

    /**
     * Decir (o corregir) a qué proveedor se le paga: quien lo pidió o quien
     * aprueba, mientras el vale siga en pie. El RUC de quien factura muchas
     * veces recién se sabe al pagar.
     */
    public function ponerProveedor(User $user, ValeGasto $vale): bool
    {
        if ($vale->estaAnulado() || $vale->estado === EstadoValeCompra::Rechazado) {
            return false;
        }

        return $user->checkPermissionTo(Permiso::GastosAprobar)
            || ($vale->solicitado_por === $user->id && $user->checkPermissionTo(Permiso::GastosSolicitar));
    }

    /**
     * Corregir el vale entero (qué, cuánto, a quién, para qué): quien lo
     * pidió o gerencia, mientras no se pague. Si ya estaba aprobado y lo
     * corrige quien no aprueba, vuelve a aprobación (lo resuelve el
     * controlador).
     */
    public function corregir(User $user, ValeGasto $vale): bool
    {
        if ($vale->estaAnulado() || $vale->estaPagado()
            || ! in_array($vale->estado, [EstadoValeCompra::Solicitado, EstadoValeCompra::Aprobado], true)) {
            return false;
        }

        return $user->checkPermissionTo(Permiso::GastosAprobar)
            || ($vale->solicitado_por === $user->id && $user->checkPermissionTo(Permiso::GastosSolicitar));
    }

    /**
     * La rebaja que da el proveedor después de aprobado (cotizó 500, cobra
     * 490): solo baja el monto, así que no vuelve a aprobación. La anota
     * quien lo pidió o gerencia, mientras no se pague.
     */
    public function rebajar(User $user, ValeGasto $vale): bool
    {
        return ! $vale->estaAnulado()
            && $vale->estado === EstadoValeCompra::Aprobado
            && ! $vale->estaPagado()
            && ($user->checkPermissionTo(Permiso::GastosAprobar)
                || ($vale->solicitado_por === $user->id && $user->checkPermissionTo(Permiso::GastosSolicitar)));
    }

    /**
     * Quien ve los vales de todas las áreas, no solo los propios.
     */
    public function veTodos(User $user): bool
    {
        return $user->checkPermissionTo(Permiso::GastosVer) || $user->checkPermissionTo(Permiso::GastosAprobar);
    }
}
