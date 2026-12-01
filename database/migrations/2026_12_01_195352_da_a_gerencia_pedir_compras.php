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
     * Gerencia ya no solo aprueba las compras: también pide las suyas, que
     * nacen aprobadas. El permiso de pedir ya existía, así que el deploy no
     * se lo da solo: se le suma aquí. Lo que se haya ajustado desde el panel
     * no se toca.
     */
    public function up(): void
    {
        app(SincronizadorPermisos::class)->sincronizar();

        Role::findOrCreate(RolBase::Gerencia->value, 'web')->givePermissionTo(Permiso::ComprasSolicitar->value);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Se corrige hacia adelante: los roles se ajustan desde el panel.
    }
};
