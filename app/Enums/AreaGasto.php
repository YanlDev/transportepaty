<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;
use App\Models\User;

/**
 * El área de la empresa que pide un vale de gasto. Sale del rol de quien
 * pide, y es por lo que después se agrupan los egresos. Son las mismas
 * áreas que los roles de la empresa (`RolBase`).
 */
enum AreaGasto: string
{
    use HasLabel;

    case Gerencia = 'gerencia';
    case AsistenteGerencia = 'asistente_gerencia';
    case Operaciones = 'operaciones';
    case Sso = 'sso';
    case CentroControl = 'centro_control';
    case Programacion = 'programacion';
    case Abastecimiento = 'abastecimiento';
    case Rrhh = 'rrhh';
    case Ti = 'ti';
    case Mecanicos = 'mecanicos';
    case Facturacion = 'facturacion';

    public function label(): string
    {
        return match ($this) {
            self::Gerencia => 'Gerencia',
            self::AsistenteGerencia => 'Asistente de Gerencia',
            self::Operaciones => 'Operaciones',
            self::Sso => 'Seguridad y Salud Ocupacional',
            self::CentroControl => 'Centro de Control',
            self::Programacion => 'Programación',
            self::Abastecimiento => 'Abastecimiento',
            self::Rrhh => 'Recursos Humanos',
            self::Ti => 'TI',
            self::Mecanicos => 'Mecánicos',
            self::Facturacion => 'Facturación',
        };
    }

    /**
     * El área de un usuario según su rol. El administrador es Programación,
     * y también pide por ahí quien no tiene un rol de la empresa: lo puede
     * corregir en el vale.
     */
    public static function deUsuario(User $usuario): self
    {
        $roles = $usuario->getRoleNames()->all();
        $tiene = fn (RolBase ...$buscados): bool => array_intersect(array_map(fn (RolBase $rol): string => $rol->value, $buscados), $roles) !== [];

        return match (true) {
            $tiene(RolBase::Gerencia) => self::Gerencia,
            $tiene(RolBase::AsistenteGerencia) => self::AsistenteGerencia,
            // Operaciones hace de taller y de almacén.
            $tiene(RolBase::Operaciones, RolBase::Taller, RolBase::Almacen) => self::Operaciones,
            $tiene(RolBase::Sso) => self::Sso,
            $tiene(RolBase::CentroControl) => self::CentroControl,
            $tiene(RolBase::Abastecimiento) => self::Abastecimiento,
            $tiene(RolBase::Rrhh) => self::Rrhh,
            $tiene(RolBase::Ti) => self::Ti,
            $tiene(RolBase::Mecanico) => self::Mecanicos,
            $tiene(RolBase::Facturacion, RolBase::Contador) => self::Facturacion,
            default => self::Programacion,
        };
    }
}
