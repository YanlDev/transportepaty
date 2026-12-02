<?php

use App\Enums\Permiso;
use App\Enums\RolBase;
use App\Models\User;
use App\Models\Viaje;
use App\Services\SincronizadorPermisos;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;

it('leaves every base role exactly as the catalog of roles says', function (): void {
    $permisosDe = fn (string $rol): array => Role::findByName($rol)->permissions->pluck('name')->sort()->values()->all();

    foreach (RolBase::vigentes() as $rol) {
        expect($permisosDe($rol->value))->toEqualCanonicalizing(array_map(fn (Permiso $permiso): string => $permiso->value, $rol->permisos()));
    }

    // Las áreas que existen en la empresa, ni una más.
    expect(array_map(fn (RolBase $rol): string => $rol->value, RolBase::vigentes()))->toBe([
        'admin', 'gerencia', 'asistente_gerencia', 'operaciones', 'sso', 'centro_control',
        'abastecimiento', 'rrhh', 'ti', 'mecanico', 'facturacion',
    ]);

    // Taller, almacén y contador se retiraron: su trabajo es de Operaciones
    // y de Facturación.
    expect(Role::query()->whereIn('name', ['taller', 'almacen', 'contador'])->exists())->toBeFalse();

    // Ya no hay rol de espera.
    expect(Role::query()->where('name', 'visor')->exists())->toBeFalse();
});

it('leaves deleting to the admin and settling tickets to fuel and accounting', function (): void {
    $eliminar = array_filter(Permiso::cases(), fn (Permiso $permiso): bool => str_ends_with($permiso->value, '.eliminar') && $permiso !== Permiso::ProgramacionEliminar);

    foreach (RolBase::cases() as $rol) {
        if ($rol === RolBase::Admin) {
            continue;
        }

        foreach ($eliminar as $permiso) {
            expect($rol->tiene($permiso))->toBeFalse("{$rol->value} no debería tener {$permiso->value}");
        }
    }

    expect(Permiso::ProgramacionCerrar->rolesPorDefecto())->toEqualCanonicalizing(['abastecimiento', 'facturacion'])
        ->and(Permiso::AbastecimientoExcederTope->rolesPorDefecto())->toBe(['gerencia', 'asistente_gerencia'])
        ->and(Permiso::ProgramacionAsignarGr->rolesPorDefecto())->toBe(['operaciones']);
});

it('lets the areas that only look see trips and drivers, ask for expense vouchers, and land on their own page', function (string $rol): void {
    $usuario = actorConRol($rol);

    expect($usuario->getAllPermissions()->pluck('name')->all())
        ->toEqualCanonicalizing(['viajes.ver', 'conductores.ver', 'gastos.solicitar']);

    // No tienen tablero: entran directo a los viajes.
    actingAs($usuario)->get(route('dashboard'))->assertRedirect(route('viajes.index'));
    actingAs($usuario)->get(route('viajes.index'))->assertSuccessful();
    actingAs($usuario)->get(route('conductores.index'))->assertSuccessful();
    actingAs($usuario)->get(route('gastos.index'))->assertSuccessful();
    actingAs($usuario)->get(route('almacen.compras.index'))->assertForbidden();
    actingAs($usuario)->get(route('abastecimiento.index'))->assertForbidden();
})->with(['sso', 'centro_control', 'ti']);

it('gives the management assistant the same as management, and operaciones the workshop and the warehouse', function (): void {
    $valores = fn (RolBase $rol): array => array_map(fn (Permiso $permiso): string => $permiso->value, $rol->permisos());

    expect($valores(RolBase::AsistenteGerencia))->toEqualCanonicalizing($valores(RolBase::Gerencia))
        ->and($valores(RolBase::Operaciones))->toContain('taller.revisar', 'almacen.ingresar', 'almacen.despachar', 'almacen.catalogo', 'compras.solicitar', 'mantenimiento.gestionar')
        ->and($valores(RolBase::Operaciones))->toHaveCount(count(array_unique($valores(RolBase::Operaciones))))
        // Facturación cobra; las compras son de gerencia.
        ->and($valores(RolBase::Facturacion))->toContain('cobranza.gestionar')
        ->and($valores(RolBase::Facturacion))->not->toContain('compras.ver', 'compras.pagar');
});

it('leaves everyone but the admin without role or loose permissions, only when told to', function (): void {
    $admin = actorConRol('admin');
    $gerente = actorConRol('gerencia')->givePermissionTo('almacen.ingresar');
    $sinNada = User::factory()->create();

    // Sin --aplicar solo muestra.
    artisan('usuarios:quitar-accesos')->assertSuccessful();
    expect($gerente->fresh()->getRoleNames()->all())->toBe(['gerencia']);

    artisan('usuarios:quitar-accesos', ['--aplicar' => true])->assertSuccessful();

    expect($gerente->fresh()->getRoleNames()->all())->toBe([])
        ->and($gerente->fresh()->getAllPermissions())->toBeEmpty()
        ->and($admin->fresh()->hasRole('admin'))->toBeTrue()
        ->and(User::query()->whereKey($sinNada->id)->exists())->toBeTrue()
        // Las cuentas siguen: solo se quedaron sin acceso.
        ->and(User::query()->count())->toBe(3);
});

it('does not restore a permission removed by hand when syncing again', function (): void {
    Role::findByName('facturacion')->revokePermissionTo('viajes.ver');
    Permission::create(['name' => 'obsoleto.ver', 'guard_name' => 'web']);

    app(SincronizadorPermisos::class)->sincronizar();

    expect(Role::findByName('facturacion')->hasPermissionTo('viajes.ver'))->toBeFalse()
        ->and(Permission::where('name', 'obsoleto.ver')->exists())->toBeFalse();
});

it('shows the roles with their permissions and the catalog grouped by module', function (): void {
    actingAs(actorConRol('admin'))
        ->get(route('roles.index'))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('roles/index')
            ->where('roles.0.name', 'admin')
            ->where('roles.0.bloqueado', true)
            ->has('modulos', count(Permiso::MODULOS))
            ->where('modulos.0.clave', 'tablero')
            // Cada módulo dice su área, para que el panel se agrupe como el menú.
            ->where('modulos.1.clave', 'programacion')
            ->where('modulos.1.area', 'Operación')
            ->where('modulos.2.clave', 'taller')
            ->where('modulos.2.area', 'Operación')
            ->where('modulos.5.clave', 'vehiculos')
            ->where('modulos.5.area', 'Flota')
            ->where('modulos.8.clave', 'conductores')
            ->where('modulos.8.area', 'Flota')
        );
});

/**
 * Gerencia ve todo (también lo que vale el almacén) y solo aprueba: las
 * compras y las excepciones; RRHH maneja conductores y
 * asistencia, y entra por el tablero como todos.
 */
it('creates the gerencia and rrhh roles by area', function (): void {
    $permisosDe = fn (string $rol): array => Role::findByName($rol, 'web')->permissions->pluck('name')->sort()->values()->all();

    $todosLosVer = collect(Permiso::valores())
        ->filter(fn (string $permiso): bool => str_ends_with($permiso, '.ver'))
        ->push('abastecimiento.exceder_tope', 'abastecimiento.despachar_no_apta', 'almacen.ver_costos', 'compras.solicitar', 'compras.aprobar', 'compras.aprobar_emergencia', 'compras.parciales', 'compras.pagar', 'gastos.solicitar', 'gastos.aprobar', 'gastos.anular', 'gastos.categorias')
        ->sort()->values()->all();

    expect($permisosDe('gerencia'))->toBe($todosLosVer)
        ->and($permisosDe('rrhh'))->toBe(collect([
            'tablero.ver',
            'conductores.ver', 'conductores.crear', 'conductores.editar',
            'asistencia.ver', 'asistencia.marcar', 'asistencia.ajustar',
            'gastos.solicitar',
        ])->sort()->values()->all());
});

it('gives every module an area', function (): void {
    foreach (array_keys(Permiso::MODULOS) as $modulo) {
        expect(Permiso::areaDeModulo($modulo))->not->toBe('Otros');
    }
});

it('keeps the roles panel for admins only', function (string $rol): void {
    actingAs(actorConRol($rol))->get(route('roles.index'))->assertForbidden();
    actingAs(actorConRol($rol))->post(route('roles.store'), ['name' => 'intruso'])->assertForbidden();
})->with(['visor', 'contador']);

it('creates a role copying the permissions of another', function (): void {
    actingAs(actorConRol('admin'))
        ->post(route('roles.store'), [
            'name' => '  Despachador ',
            'copiar_de' => Role::findByName('operaciones')->id,
        ])
        ->assertRedirect();

    $rol = Role::findByName('despachador');

    expect($rol->permissions->pluck('name')->all())
        ->toEqualCanonicalizing(Role::findByName('operaciones')->permissions->pluck('name')->all());
});

it('rejects a duplicated role name or an unknown permission', function (): void {
    actingAs(actorConRol('admin'))
        ->post(route('roles.store'), ['name' => 'operaciones'])
        ->assertSessionHasErrors('name');

    actingAs(actorConRol('admin'))
        ->post(route('roles.store'), ['name' => 'nuevo', 'permisos' => ['viajes.volar']])
        ->assertSessionHasErrors('permisos.0');
});

it('saves the permissions checked for a role', function (): void {
    $rol = Role::create(['name' => 'despachador', 'guard_name' => 'web']);

    actingAs(actorConRol('admin'))
        ->put(route('roles.update', $rol), [
            'name' => 'despachador',
            'permisos' => ['programacion.ver', 'programacion.crear', 'programacion.avisar'],
        ])
        ->assertRedirect(route('roles.index', ['rol' => $rol->id]));

    expect($rol->fresh()->permissions->pluck('name')->all())
        ->toEqualCanonicalizing(['programacion.ver', 'programacion.crear', 'programacion.avisar']);
});

it('never lets the admin role be edited or deleted', function (): void {
    $admin = Role::findByName('admin');

    actingAs(actorConRol('admin'))
        ->put(route('roles.update', $admin), ['name' => 'admin', 'permisos' => []]);
    actingAs(actorConRol('admin'))->delete(route('roles.destroy', $admin));

    expect(Role::findByName('admin')->permissions)->toHaveCount(count(Permiso::cases()));
});

it('does not delete a role that still has users', function (): void {
    actingAs(actorConRol('admin'))->delete(route('roles.destroy', Role::findByName('ti')));

    expect(Role::where('name', 'ti')->exists())->toBeFalse();

    actorConRol('taller');
    actingAs(actorConRol('admin'))->delete(route('roles.destroy', Role::findByName('taller')));

    expect(Role::where('name', 'taller')->exists())->toBeTrue();
});

it('lets a custom role do exactly what was checked for it', function (): void {
    Role::create(['name' => 'anulador', 'guard_name' => 'web'])
        ->givePermissionTo(['viajes.ver', 'viajes.anular']);
    $viaje = Viaje::factory()->create();

    actingAs(actorConRol('anulador'))
        ->post(route('viajes.anular', $viaje), ['motivo' => 'Reemitida'])
        ->assertRedirect();

    actingAs(actorConRol('anulador'))
        ->delete(route('viajes.destroy', $viaje))
        ->assertForbidden();
});

it('adds per-user permissions on top of the role', function (): void {
    $usuario = actorConRol('visor');

    actingAs(actorConRol('admin'))
        ->put(route('usuarios.update', $usuario), [
            // Fijos: los que sortea la factory no siempre pasan la validación
            // del formulario.
            'name' => 'Visor Con Extra',
            'username' => 'visor_extra',
            'role' => 'visor',
            'permisos' => ['viajes.anular'],
        ])
        ->assertRedirect(route('usuarios.index'));

    $usuario = User::find($usuario->id);

    expect($usuario->getDirectPermissions()->pluck('name')->all())->toBe(['viajes.anular'])
        ->and($usuario->can('anular', Viaje::factory()->create()))->toBeTrue()
        ->and(actorConRol('visor')->can('anular', Viaje::factory()->create()))->toBeFalse();
});

it('shares the session permissions with the frontend', function (): void {
    $usuario = actorConRol('contador')->givePermissionTo('clientes.ver');

    actingAs($usuario)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.permisos', fn ($permisos): bool => collect($permisos)->contains('clientes.ver')
                && collect($permisos)->contains('cobranza.ver')
                && ! collect($permisos)->contains('viajes.anular'))
        );
});

it('moves the system screens under settings and keeps the old urls working', function (): void {
    expect(route('usuarios.index', absolute: false))->toBe('/settings/usuarios')
        ->and(route('roles.index', absolute: false))->toBe('/settings/roles')
        ->and(route('whatsapp.index', absolute: false))->toBe('/settings/whatsapp');

    actingAs(actorConRol('admin'))->get('/usuarios')->assertRedirect('/settings/usuarios');
    actingAs(actorConRol('admin'))->get('/roles')->assertRedirect('/settings/roles');
    actingAs(actorConRol('admin'))->get('/whatsapp')->assertRedirect('/settings/whatsapp');
});

it('says who has each role', function (): void {
    $dania = User::factory()->create(['name' => 'Dania', 'username' => 'dania'])->assignRole('abastecimiento');

    actingAs(actorConRol('admin'))
        ->get(route('roles.index'))
        ->assertInertia(fn (Assert $page) => $page->where('roles', function ($roles) use ($dania): bool {
            $abastecimiento = collect($roles)->firstWhere('name', 'abastecimiento');

            return $abastecimiento['miembros'] === [['id' => $dania->id, 'nombre' => 'Dania', 'usuario' => 'dania']];
        }));
});
