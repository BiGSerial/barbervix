<?php

namespace App\Domain\Audit;

/**
 * Textos legíveis do histórico (auditoria). Ficam no servidor para que web,
 * Android e relatórios mostrem a mesma descrição.
 */
final class AuditCatalog
{
    /** Categorias para filtro rápido: chave => [rótulo, prefixos de ação]. */
    public const CATEGORIES = [
        'access' => ['Acessos', ['auth.']],
        'team' => ['Equipe', ['member.']],
        'units' => ['Unidades', ['unit.']],
        'organization' => ['Barbearia', ['organization.']],
    ];

    private const ACTIONS = [
        'auth.login' => 'Entrou no sistema',
        'auth.login_failed' => 'Tentativa de acesso recusada',
        'auth.password_changed' => 'Trocou a senha',
        'auth.logout' => 'Saiu do sistema',
        'auth.password_reset_by_support' => 'Senha redefinida pelo suporte',
        'organization.created' => 'Barbearia criada',
        'organization.branding_updated' => 'Marca atualizada',
        'organization.logo_updated' => 'Logo atualizado',
        'organization.logo_removed' => 'Logo removido',
        'unit.created' => 'Unidade criada',
        'unit.updated' => 'Unidade alterada',
        'member.created' => 'Pessoa adicionada à equipe',
        'member.updated' => 'Acesso alterado',
        'member.disabled' => 'Acesso desativado',
        'member.active' => 'Acesso reativado',
    ];

    private const FIELDS = [
        'name' => 'Nome',
        'display_name' => 'Nome de exibição',
        'brand_color' => 'Cor da marca',
        'logo' => 'Logo',
        'timezone' => 'Fuso horário',
        'phone' => 'Telefone',
        'address_line' => 'Endereço',
        'city' => 'Cidade',
        'state' => 'UF',
        'latitude' => 'Latitude',
        'longitude' => 'Longitude',
        'checkin_radius_m' => 'Raio de check-in (m)',
        'status' => 'Situação',
        'role' => 'Perfil',
        'role_id' => 'Perfil',
        'all_units' => 'Todas as unidades',
        'unit_ids' => 'Unidades',
        'units' => 'Unidades',
        'user_id' => 'Pessoa',
        'reason' => 'Motivo',
    ];

    private const VALUES = [
        'active' => 'Ativo',
        'inactive' => 'Inativo',
        'disabled' => 'Desativado',
    ];

    public static function title(string $action): string
    {
        return self::ACTIONS[$action] ?? $action;
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @return list<array{field: string, label: string, from: string|null, to: string|null}>
     */
    public static function changes(?array $old, ?array $new): array
    {
        $fields = array_unique(array_merge(array_keys($old ?? []), array_keys($new ?? [])));
        $changes = [];
        foreach ($fields as $field) {
            if (in_array($field, ['id', 'organization_id', 'created_at', 'updated_at'], true)) {
                continue;
            }
            $changes[] = [
                'field' => $field,
                'label' => self::FIELDS[$field] ?? $field,
                'from' => $old === null ? null : self::format($old[$field] ?? null),
                'to' => $new === null ? null : self::format($new[$field] ?? null),
            ];
        }

        return $changes;
    }

    /** @return list<string>|null */
    public static function prefixesFor(string $category): ?array
    {
        return self::CATEGORIES[$category][1] ?? null;
    }

    private static function format(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'Sim' : 'Não',
            is_array($value) => implode(', ', array_map(fn ($v) => is_scalar($v) ? (string) $v : (string) json_encode($v), $value)),
            is_string($value) => self::VALUES[$value] ?? $value,
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value),
        };
    }
}
