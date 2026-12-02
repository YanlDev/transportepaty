<?php

use App\Enums\Permiso;
use App\Enums\RolBase;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Facturación cobra los fletes; gastar es de gerencia. El rol veía los
     * vales de gasto de todas las áreas porque se pensó que después los
     * pagaba: ya no. Sigue pidiendo los suyos.
     */
    public function up(): void
    {
        $facturacion = Role::query()->where('name', RolBase::Facturacion->value)->where('guard_name', 'web')->first();

        if ($facturacion?->hasPermissionTo(Permiso::GastosVer->value)) {
            $facturacion->revokePermissionTo(Permiso::GastosVer->value);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Se corrige hacia adelante: los roles se ajustan desde el panel.
    }
};
