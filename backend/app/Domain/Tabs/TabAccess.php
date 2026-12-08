<?php

namespace App\Domain\Tabs;

use App\Domain\Access\Permission;
use App\Domain\Agenda\AgendaAccess;
use App\Models\Tab;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;

/** Quem pode fazer o quê na comanda (tabela de permissões da 1.6). */
final class TabAccess
{
    public function __construct(private readonly TenantContext $context, private readonly AgendaAccess $agenda) {}

    public function canViewUnit(Unit $unit): bool
    {
        return $this->context->canAccessUnit($unit)
            && ($this->context->can(Permission::TabsView) || $this->context->can(Permission::TabsManage) || $this->ownOnly());
    }

    /** Profissional sem visão da unidade: só as próprias comandas. */
    public function ownOnly(): bool
    {
        return ! $this->context->can(Permission::TabsView) && ! $this->context->can(Permission::TabsManage)
            && $this->context->can(Permission::TabsOwn) && $this->agenda->ownProfessionalId() !== null;
    }

    public function ownProfessionalId(): ?string
    {
        return $this->agenda->ownProfessionalId();
    }

    public function isOwn(Tab $tab): bool
    {
        $own = $this->agenda->ownProfessionalId();

        return $own !== null && $tab->professional_id === $own;
    }

    public function canView(Tab $tab): bool
    {
        if (! $this->context->canAccessUnit($tab->unit)) {
            return false;
        }

        return $this->context->can(Permission::TabsView) || $this->context->can(Permission::TabsManage)
            || ($this->context->can(Permission::TabsOwn) && $this->isOwn($tab));
    }

    public function canManage(Unit $unit): bool
    {
        return $this->context->can(Permission::TabsManage) && $this->context->canAccessUnit($unit);
    }

    /** Incluir/remover serviços: recepção/gerência ou o próprio profissional (M5). */
    public function canEditItems(Tab $tab): bool
    {
        return $tab->status === Tab::OPEN
            && ($this->canManage($tab->unit) || ($this->context->can(Permission::TabsOwn) && $this->isOwn($tab) && $this->context->canAccessUnit($tab->unit)));
    }

    public function canDiscount(Tab $tab): bool
    {
        return $tab->status === Tab::OPEN && $this->context->can(Permission::TabsDiscount) && $this->context->canAccessUnit($tab->unit);
    }

    /** @return list<string> */
    public function actions(Tab $tab): array
    {
        $manage = $this->canManage($tab->unit);
        $actions = [];
        if ($this->canEditItems($tab)) {
            $actions[] = 'add_item';
        }
        if ($this->canDiscount($tab)) {
            $actions[] = 'adjust';
        }
        if ($manage && $tab->status === Tab::OPEN && $tab->items->isNotEmpty()) {
            $actions[] = 'close';
        }
        if ($manage && $tab->status === Tab::CLOSED) {
            $actions[] = 'reopen';
        }
        if (in_array($tab->status, [Tab::OPEN, Tab::CLOSED], true) && $this->context->can(Permission::TabsCancel) && $this->context->canAccessUnit($tab->unit)) {
            $actions[] = 'cancel';
        }

        return $actions;
    }

    /** @return list<string> */
    public function itemActions(Tab $tab): array
    {
        return array_values(array_filter([
            $this->canEditItems($tab) ? 'remove' : null,
            $this->canManage($tab->unit) && $tab->status === Tab::OPEN ? 'change_professional' : null,
            $this->canDiscount($tab) ? 'adjust' : null,
        ]));
    }
}
