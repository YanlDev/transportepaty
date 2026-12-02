<?php

use App\Enums\RolBase;
use App\Services\SincronizadorPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Los roles pasan a ser las áreas que existen en la empresa: Gerencia,
     * Asistente de Gerencia, Operaciones, Seguridad y Salud Ocupacional,
     * Centro de Control, Abastecimiento, Recursos Humanos, TI, Mecánicos y
     * Facturación (Programación es el administrador).
     *
     * - Cada uno queda con su paquete de `RolBase`.
     * - «Contador» pasa a llamarse «Facturación», con su gente.
     * - «Taller» y «Almacén» se retiran: su trabajo es de Operaciones. Si
     *   alguien los tuviera todavía, se dejan para no quitarle el acceso sin
     *   que nadie lo decida.
     * - Los avisos que iban a esos roles van al área que los reemplaza.
     *
     * A los usuarios no se les toca nada acá: eso lo hace, cuando se decida,
     * `php artisan usuarios:quitar-accesos`.
     */
    public function up(): void
    {
        app(SincronizadorPermisos::class)->aplicarRolesBase();

        $facturacion = Role::findByName(RolBase::Facturacion->value, 'web');
        $contador = Role::query()->where('name', RolBase::Contador->value)->where('guard_name', 'web')->first();

        if ($contador !== null) {
            $contador->users()->get()->each(function ($usuario) use ($facturacion, $contador): void {
                $usuario->assignRole($facturacion);
                $usuario->removeRole($contador);
            });
            $contador->delete();
        }

        foreach ([RolBase::Taller, RolBase::Almacen] as $retirado) {
            $rol = Role::query()->where('name', $retirado->value)->where('guard_name', 'web')->first();

            if ($rol !== null && ! $rol->users()->exists()) {
                $rol->delete();
            }
        }

        if (Schema::hasTable('configuracion_alertas')) {
            $reemplazo = [
                RolBase::Taller->value => RolBase::Operaciones->value,
                RolBase::Almacen->value => RolBase::Operaciones->value,
                RolBase::Contador->value => RolBase::Facturacion->value,
            ];

            foreach (DB::table('configuracion_alertas')->get(['id', 'roles']) as $fila) {
                $roles = json_decode((string) $fila->roles, true) ?: [];
                $nuevos = array_values(array_unique(array_map(fn (string $rol): string => $reemplazo[$rol] ?? $rol, $roles)));

                if ($nuevos !== $roles) {
                    DB::table('configuracion_alertas')->where('id', $fila->id)->update(['roles' => json_encode($nuevos)]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Se corrige hacia adelante: los roles se ajustan desde el panel.
    }
};
