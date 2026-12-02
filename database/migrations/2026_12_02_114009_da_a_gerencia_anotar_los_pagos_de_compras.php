<?php

use App\Enums\Permiso;
use App\Enums\RolBase;
use App\Services\SincronizadorPermisos;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Gerencia aprueba las compras y suele ser quien hace la transferencia,
     * pero el permiso de anotar pagos se creó después que el rol y el deploy
     * no se lo dio: en prod lo tenían solo algunos gerentes, puesto a mano.
     * Se le suma al rol; lo ajustado desde el panel no se toca.
     */
    public function up(): void
    {
        app(SincronizadorPermisos::class)->sincronizar();

        Role::findOrCreate(RolBase::Gerencia->value, 'web')->givePermissionTo(Permiso::ComprasPagar->value);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Se corrige hacia adelante: los roles se ajustan desde el panel.
    }
};
