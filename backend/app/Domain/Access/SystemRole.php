<?php

namespace App\Domain\Access;

/**
 * Perfis padrão criados em toda organização. Perfis personalizados ficam para
 * entrega futura (ver docs/etapa-1/1.1-fundacao.md, Limitações).
 */
enum SystemRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Cashier = 'cashier';
    case Professional = 'professional';
    case Viewer = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Proprietário',
            self::Manager => 'Gerente',
            self::Cashier => 'Recepção/Caixa',
            self::Professional => 'Profissional',
            self::Viewer => 'Consulta',
        };
    }

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => Permission::cases(),
            self::Manager => [
                Permission::UnitsView, Permission::UnitsManage,
                Permission::MembersView, Permission::MembersManage,
                Permission::AuditView,
            ],
            self::Cashier => [Permission::UnitsView, Permission::MembersView],
            self::Professional => [Permission::UnitsView],
            self::Viewer => [Permission::UnitsView, Permission::MembersView],
        };
    }
}
