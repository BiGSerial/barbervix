<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Quem sou eu e onde posso atuar. As permissões listadas servem apenas para a
 * interface decidir o que mostrar; o servidor checa de novo em cada ação.
 */
final class MeController extends Controller
{
    public function __invoke(Request $request, TenantContext $context): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $memberships = $user->memberships()
            ->with(['role', 'units'])
            ->where('status', Membership::STATUS_ACTIVE)
            ->get();

        $organizations = Organization::query()
            ->whereIn('id', $memberships->pluck('organization_id'))
            ->where('status', Organization::STATUS_ACTIVE)
            ->get()
            ->keyBy('id');

        $result = $memberships
            ->filter(fn (Membership $m) => $organizations->has($m->organization_id))
            ->map(function (Membership $m) use ($organizations, $context) {
                $units = $m->all_units
                    ? $context->withoutTenancy(fn () => Unit::query()
                        ->where('organization_id', $m->organization_id)
                        ->where('status', Unit::STATUS_ACTIVE)
                        ->orderBy('name')->get())
                    : $m->units->where('status', Unit::STATUS_ACTIVE)->sortBy('name');

                return [
                    'id' => $m->organization_id,
                    'name' => $organizations[$m->organization_id]->name,
                    'membership_id' => $m->id,
                    'role' => ['key' => $m->role->key, 'name' => $m->role->name],
                    'permissions' => $m->role->permissions,
                    'all_units' => $m->all_units,
                    'units' => $units->map(fn (Unit $u) => [
                        'id' => $u->id, 'name' => $u->name, 'timezone' => $u->timezone,
                    ])->values(),
                ];
            })->values();

        return response()->json(['data' => [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'must_change_password' => $user->must_change_password,
            ],
            'organizations' => $result,
        ]]);
    }
}
