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
     * Gerencia y la asistente de gerencia también piden vales de gasto: los
     * suyos nacen aprobados. El permiso de pedir ya existía, así que el
     * deploy no se lo da solo a los roles.
     */
    public function up(): void
    {
        app(SincronizadorPermisos::class)->sincronizar();

        foreach ([RolBase::Gerencia, RolBase::AsistenteGerencia] as $rol) {
            Role::findOrCreate($rol->value, 'web')->givePermissionTo(Permiso::GastosSolicitar->value);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Se corrige hacia adelante: los roles se ajustan desde el panel.
    }
};
