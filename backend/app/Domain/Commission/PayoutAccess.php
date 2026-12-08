<?php

namespace App\Domain\Commission;

use App\Domain\Access\Permission;
use App\Domain\Agenda\AgendaAccess;
use App\Models\CommissionPayout;
use App\Support\Tenancy\TenantContext;

/** Quem vê e o que pode fazer com um acerto (1.14, R1, R9, R12, R14). */
final class PayoutAccess
{
    public function __construct(private readonly TenantContext $context, private readonly AgendaAccess $agenda) {}

    public function canManage(?string $unitId = null): bool
    {
        return $this->context->can(Permission::CommissionsManage)
            && ($unitId === null || $this->context->accessibleUnitIds() === null || in_array($unitId, $this->context->accessibleUnitIds(), true));
    }

    public function canSeeAll(string $unitId): bool
    {
        return ($this->context->can(Permission::CommissionsManage) || $this->context->can(Permission::CommissionsView))
            && ($this->context->accessibleUnitIds() === null || in_array($unitId, $this->context->accessibleUnitIds(), true));
    }

    public function isOwn(CommissionPayout $payout): bool
    {
        return $this->context->can(Permission::CommissionsOwn) && $this->ownProfessionalId() === $payout->professional_id;
    }

    public function canSee(CommissionPayout $payout): bool
    {
        return $this->canSeeAll($payout->unit_id) || $this->isOwn($payout);
    }

    public function ownProfessionalId(): ?string
    {
        return $this->agenda->ownProfessionalId();
    }

    /** @return list<string> */
    public function actions(CommissionPayout $payout): array
    {
        $actions = ['pdf'];
        if ($payout->status === CommissionPayout::PENDING && $this->isOwn($payout)) {
            array_push($actions, 'sign', 'dispute');
        }
        if (in_array($payout->status, [CommissionPayout::PENDING, CommissionPayout::DISPUTED], true) && $this->canManage($payout->unit_id)) {
            $actions[] = 'cancel';
        }

        return $actions;
    }
}
