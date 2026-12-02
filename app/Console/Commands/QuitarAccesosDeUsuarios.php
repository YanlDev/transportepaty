<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SincronizadorPermisos;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Deja a todos los usuarios sin rol y sin permisos sueltos, para repartirlos
 * de nuevo uno por uno desde el panel. Las cuentas no se tocan: siguen con
 * su usuario y su contraseña, solo que no entran a ninguna pantalla hasta
 * que se les dé su rol.
 *
 * El administrador no se toca nunca: es quien después reparte.
 *
 * Sin `--aplicar` solo muestra lo que quitaría.
 */
#[Signature('usuarios:quitar-accesos
    {--aplicar : Quita los roles y los permisos; sin esto solo los muestra}
    {--usuario=* : Solo estos usuarios (por su nombre de usuario)}')]
#[Description('Deja a los usuarios (menos al administrador) sin rol ni permisos sueltos, para repartirlos de nuevo.')]
class QuitarAccesosDeUsuarios extends Command
{
    public function handle(): int
    {
        $soloEstos = array_filter((array) $this->option('usuario'));

        $usuarios = User::query()
            ->with(['roles:id,name', 'permissions:id,name'])
            ->when($soloEstos !== [], fn ($query) => $query->whereIn('username', $soloEstos))
            ->orderBy('username')
            ->get()
            ->reject(fn (User $usuario): bool => $usuario->hasRole(SincronizadorPermisos::ROL_ADMIN))
            ->filter(fn (User $usuario): bool => $usuario->roles->isNotEmpty() || $usuario->permissions->isNotEmpty())
            ->values();

        if ($usuarios->isEmpty()) {
            $this->components->info('Nadie tiene rol ni permisos que quitar (el administrador no se toca).');

            return self::SUCCESS;
        }

        $this->table(['Usuario', 'Nombre', 'Rol', 'Permisos sueltos'], $usuarios->map(fn (User $usuario): array => [
            $usuario->username,
            $usuario->name,
            $usuario->roles->pluck('name')->implode(', ') ?: '—',
            $usuario->permissions->count() ?: '—',
        ])->all());

        if (! $this->option('aplicar')) {
            $this->components->warn("Simulación: {$usuarios->count()} usuarios quedarían sin acceso. Con --aplicar se guarda.");

            return self::SUCCESS;
        }

        DB::transaction(function () use ($usuarios): void {
            foreach ($usuarios as $usuario) {
                $usuario->syncRoles([]);
                $usuario->syncPermissions([]);
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->components->info("Listo: {$usuarios->count()} usuarios quedaron sin rol ni permisos. Repártelos desde Usuarios.");

        return self::SUCCESS;
    }
}
