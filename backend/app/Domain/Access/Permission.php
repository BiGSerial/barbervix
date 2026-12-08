<?php

namespace App\Domain\Access;

/**
 * Catálogo de permissões granulares.
 *
 * Fonte única da verdade: o front recebe a lista efetiva do usuário via /me
 * apenas para exibir/ocultar ações; toda checagem real acontece no servidor.
 * Novas permissões são adicionadas a cada entrega, junto com a regra que protegem.
 */
enum Permission: string
{
    case OrganizationManage = 'organization.manage';
    case UnitsView = 'units.view';
    case UnitsManage = 'units.manage';
    case MembersView = 'members.view';
    case MembersManage = 'members.manage';
    case AuditView = 'audit.view';

    public function label(): string
    {
        return match ($this) {
            self::OrganizationManage => 'Gerenciar organização',
            self::UnitsView => 'Ver unidades',
            self::UnitsManage => 'Cadastrar e alterar unidades',
            self::MembersView => 'Ver equipe',
            self::MembersManage => 'Cadastrar e alterar equipe e perfis',
            self::AuditView => 'Ver auditoria',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }
}
