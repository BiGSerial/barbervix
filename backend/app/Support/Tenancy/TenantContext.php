<?php

namespace App\Support\Tenancy;

use App\Domain\Access\Permission;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Unit;
use LogicException;

/**
 * Organização (e vínculo do usuário) da requisição atual.
 *
 * Preenchido pelo middleware ResolveOrganization depois de validar que o usuário
 * autenticado tem vínculo ativo. Modelos com BelongsToOrganization dependem dele:
 * sem contexto, a consulta falha em vez de retornar dados de todas as organizações.
 */
final class TenantContext
{
    private ?Organization $organization = null;

    private ?Membership $membership = null;

    private bool $bypass = false;

    public function set(Organization $organization, ?Membership $membership): void
    {
        $this->organization = $organization;
        $this->membership = $membership;
    }

    /**
     * Executa como sistema dentro de uma barbearia (comandos agendados): escopo e gravações
     * presos a ela; o contexto anterior volta no fim.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function asOrganization(Organization $organization, callable $callback): mixed
    {
        $previous = [$this->organization, $this->membership];
        $this->set($organization, null);
        try {
            return $callback();
        } finally {
            $previous[0] !== null ? $this->set($previous[0], $previous[1]) : $this->clear();
        }
    }

    public function clear(): void
    {
        $this->organization = null;
        $this->membership = null;
    }

    public function has(): bool
    {
        return $this->organization !== null;
    }

    public function organization(): Organization
    {
        return $this->organization ?? throw new LogicException('Contexto de organização não definido.');
    }

    public function organizationId(): string
    {
        return $this->organization()->id;
    }

    public function membership(): Membership
    {
        return $this->membership ?? throw new LogicException('Vínculo do usuário não definido.');
    }

    public function can(Permission $permission): bool
    {
        return $this->membership?->hasPermission($permission) ?? false;
    }

    public function canAccessUnit(Unit $unit): bool
    {
        return $this->membership !== null
            && $unit->organization_id === $this->organizationId()
            && $this->membership->canAccessUnit($unit);
    }

    /**
     * Unidades que a pessoa acessa (null = todas da organização).
     *
     * @return list<string>|null
     */
    public function accessibleUnitIds(): ?array
    {
        $membership = $this->membership();

        return $membership->all_units ? null : array_values($membership->units->pluck('id')->all());
    }

    /** Unidade da organização que a pessoa acessa, ou null (tratado como "não encontrado"). */
    public function accessibleUnit(string $id): ?Unit
    {
        $unit = Unit::query()->find($id);

        return $unit && $this->canAccessUnit($unit) ? $unit : null;
    }

    /**
     * Executa código de sistema (comandos, jobs de plataforma) sem o filtro de tenant.
     * Uso restrito: nunca chamar a partir de código acionado por requisição de usuário.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withoutTenancy(callable $callback): mixed
    {
        $previous = $this->bypass;
        $this->bypass = true;

        try {
            return $callback();
        } finally {
            $this->bypass = $previous;
        }
    }

    public function bypassed(): bool
    {
        return $this->bypass;
    }
}
