<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

final class RoleController extends Controller
{
    public function index(TenantContext $context): JsonResponse
    {
        $this->authorizePermission(Permission::MembersView);
        $actorRole = $context->membership()->role;

        $roles = Role::query()->orderBy('name')->get()->map(fn (Role $role) => [
            'id' => $role->id,
            'key' => $role->key,
            'name' => $role->name,
            'is_system' => $role->is_system,
            'permissions' => collect($role->permissions)
                ->map(fn (string $p) => ['key' => $p, 'label' => Permission::tryFrom($p)?->label() ?? $p])
                ->values(),
            // O servidor informa quais perfis este usuário pode conceder.
            'assignable' => $context->can(Permission::MembersManage) && $role->isSubsetOf($actorRole),
        ]);

        return response()->json(['data' => $roles]);
    }
}
