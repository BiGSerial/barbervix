<?php

namespace App\Domain\Cash;

use App\Domain\Access\Permission;
use App\Domain\Checkout\CheckoutProviders;
use App\Models\CashSession;
use App\Models\Tab;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;

/** Quem pode fazer o quê no caixa (tabela de permissões da 1.7). */
final class CashAccess
{
    public function __construct(private readonly TenantContext $context) {}

    public function canOperate(Unit $unit): bool
    {
        return $this->context->can(Permission::CashOperate) && $this->context->canAccessUnit($unit);
    }

    public function canManage(Unit $unit): bool
    {
        return $this->context->can(Permission::CashManage) && $this->context->canAccessUnit($unit);
    }

    /** Conferência cega (F17): o esperado do caixa aberto só para a gerência. */
    public function canSeeExpected(CashSession $session): bool
    {
        return $session->status === CashSession::CLOSED ? $this->canOperate($session->unit) : $this->canManage($session->unit);
    }

    public function canClose(CashSession $session): bool
    {
        if ($session->status !== CashSession::OPEN) {
            return false;
        }

        return $this->canManage($session->unit)
            || ($this->canOperate($session->unit) && $session->opened_by === $this->userId());
    }

    /** @return list<string> */
    public function sessionActions(CashSession $session): array
    {
        if ($session->status !== CashSession::OPEN || ! $this->canOperate($session->unit)) {
            return [];
        }

        return $this->canClose($session) ? ['receive', 'supply', 'withdrawal', 'close'] : ['receive', 'supply', 'withdrawal'];
    }

    /** @return list<string> */
    public function tabActions(Tab $tab, ?CashSession $open): array
    {
        $actions = [];
        if ($tab->status === Tab::CLOSED && $open !== null && $this->canOperate($tab->unit)) {
            $actions[] = 'pay';
            if (app(CheckoutProviders::class)->current() !== null) {
                $actions[] = 'external_checkout'; // simulador fora de produção ou conta da operadora conectada
            }
        }
        if ($tab->status === Tab::PAID && $open !== null && $this->canManage($tab->unit)) {
            $actions[] = 'refund';
        }
        if ($tab->status === Tab::PAID && ($this->canOperate($tab->unit) || $this->context->can(Permission::TabsView))) {
            $actions[] = 'receipt';
        }

        return $actions;
    }

    private function userId(): ?string
    {
        $id = auth()->id();

        return $id === null ? null : (string) $id;
    }
}
