<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permission;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

abstract class Controller
{
    /** Checagem de permissão no servidor (a interface apenas oculta botões). */
    protected function authorizePermission(Permission $permission): void
    {
        if (! app(TenantContext::class)->can($permission)) {
            throw new AuthorizationException('Você não tem permissão para esta ação.');
        }
    }
}
