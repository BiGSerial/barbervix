<?php

namespace App\Domain\Agenda;

use App\Domain\Access\Permission;
use App\Models\Appointment;
use App\Models\Professional;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;

/** Quem vê e quem mexe na agenda (permissões da 1.3). */
final class AgendaAccess
{
    /** Acesso (membership) para o qual o cache vale. */
    private ?string $ownLoaded = null;

    private ?string $own = null;

    public function __construct(private readonly TenantContext $context) {}

    /** Profissional vinculado ao acesso de quem está usando, se houver. */
    public function ownProfessionalId(): ?string
    {
        // Cache amarrado ao acesso atual: o objeto pode sobreviver entre requisições (testes, Octane).
        $membershipId = $this->context->membership()->id;
        if ($this->ownLoaded !== $membershipId) {
            $id = Professional::query()->where('membership_id', $membershipId)->value('id');
            $this->own = is_string($id) ? $id : null;
            $this->ownLoaded = $membershipId;
        }

        return $this->own;
    }

    public function canViewUnit(Unit $unit): bool
    {
        return $this->context->can(Permission::AgendaView) && $this->context->canAccessUnit($unit);
    }

    public function canManage(Unit $unit): bool
    {
        return $this->context->can(Permission::AgendaManage) && $this->context->canAccessUnit($unit);
    }

    /** Vê a unidade inteira ou só a própria coluna (profissional)? null = nada. */
    public function viewScope(Unit $unit): ?string
    {
        if ($this->canViewUnit($unit)) {
            return 'unit';
        }

        return $this->context->can(Permission::AgendaOwn) && $this->ownProfessionalId() !== null && $this->context->canAccessUnit($unit) ? 'own' : null;
    }

    public function canView(Appointment $appointment): bool
    {
        return match ($this->viewScope($appointment->unit)) {
            'unit' => true,
            'own' => $appointment->professional_id === $this->ownProfessionalId(),
            default => false,
        };
    }

    public function canSeeContacts(): bool
    {
        return $this->context->can(Permission::ClientsView);
    }

    /** @return list<string> */
    public function allowedActions(Appointment $appointment): array
    {
        if (! $this->canManage($appointment->unit) || $appointment->status !== Appointment::SCHEDULED) {
            return [];
        }
        $now = now();
        $actions = [];
        if ($appointment->starts_at->greaterThan($now)) {
            $actions[] = 'reschedule';
        }
        if ($appointment->ends_at->greaterThan($now)) {
            $actions[] = 'cancel';
        }

        return $actions;
    }
}
