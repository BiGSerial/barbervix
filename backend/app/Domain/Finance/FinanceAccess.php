<?php

namespace App\Domain\Finance;

use App\Domain\Access\Permission;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;

/** Quem vê e quem lança no financeiro (F1, F2). Falha fechada: sem a unidade, nada. */
final class FinanceAccess
{
    public function __construct(private readonly TenantContext $context) {}

    public function canView(Unit $unit): bool
    {
        return $this->context->canAccessUnit($unit) && $this->context->can(Permission::FinanceView);
    }

    public function canManage(Unit $unit): bool
    {
        return $this->context->canAccessUnit($unit) && $this->context->can(Permission::FinanceManage);
    }
}
