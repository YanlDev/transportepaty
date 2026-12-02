<?php

use App\Enums\Permiso;
use App\Enums\RolBase;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Contabilidad lleva el cobro de los fletes, no las compras: las compras
     * las aprueba y las paga gerencia. Donde el rol de contador las tuviera,
     * se le quitan.
     */
    public function up(): void
    {
        $contador = Role::query()->where('name', RolBase::Contador->value)->where('guard_name', 'web')->first();

        foreach ([Permiso::ComprasVer, Permiso::ComprasPagar] as $permiso) {
            if ($contador?->hasPermissionTo($permiso->value)) {
                $contador->revokePermissionTo($permiso->value);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Se corrige hacia adelante: los roles se ajustan desde el panel.
    }
};
