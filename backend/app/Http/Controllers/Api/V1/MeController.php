<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Navigation\Screen;
use App\Domain\Preferences\UserPreferences;
use App\Http\Controllers\Controller;
use App\Models\MemberInvitation;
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

        $preferences = UserPreferences::resolve($user->preferences);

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
            ->map(function (Membership $m) use ($organizations, $context, $preferences) {
                $units = $m->all_units
                    ? $context->withoutTenancy(fn () => Unit::query()
                        ->where('organization_id', $m->organization_id)
                        ->where('status', Unit::STATUS_ACTIVE)
                        ->orderBy('name')->get())
                    : $m->units->where('status', Unit::STATUS_ACTIVE)->sortBy('name');

                $organization = $organizations[$m->organization_id];
                $start = Screen::startFor($m, $preferences['start_page']);

                return [
                    'id' => $m->organization_id,
                    'name' => $organization->publicName(),
                    'branding' => $organization->branding(),
                    // Menu e tela inicial decididos aqui; a interface só desenha.
                    'navigation' => array_map(fn (Screen $s) => [
                        'key' => $s->value,
                        'label' => $s->label(),
                        'path' => $s->path(),
                        'section' => $s->section(),
                    ], Screen::availableTo($m)),
                    'start_path' => $start?->path(),
                    'membership_id' => $m->id,
                    'role' => ['key' => $m->role->key, 'name' => $m->role->name],
                    'permissions' => $m->role->permissions,
                    'all_units' => $m->all_units,
                    'units' => $units->map(fn (Unit $u) => [
                        'id' => $u->id, 'name' => $u->name, 'timezone' => $u->timezone,
                    ])->values(),
                ];
            })->values();

        // C18: convites pendentes e válidos para o e-mail desta pessoa, de qualquer barbearia.
        $invitations = $context->withoutTenancy(fn () => MemberInvitation::query()
            ->with('role')
            ->where('email_hash', $user->email_hash)
            ->where('status', MemberInvitation::PENDING)
            ->where('expires_at', '>', now())
            ->orderBy('created_at')
            ->get());
        $inviting = $context->withoutTenancy(fn () => Organization::query()
            ->whereIn('id', $invitations->pluck('organization_id'))
            ->where('status', Organization::STATUS_ACTIVE)
            ->get()->keyBy('id'));

        return response()->json(['data' => [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'must_change_password' => $user->must_change_password,
                'preferences' => $preferences,
                ...PhotoController::describe($user), // 1.19b
            ],
            'preference_options' => [
                'start_page' => array_map(fn (string $key) => [
                    'key' => $key, 'label' => Screen::from($key)->label(),
                ], UserPreferences::startPageOptions()),
            ],
            'organizations' => $result,
            'invitations' => $invitations
                ->filter(fn (MemberInvitation $i) => $inviting->has($i->organization_id))
                ->map(fn (MemberInvitation $i) => [
                    'id' => $i->id,
                    'organization' => [
                        'name' => $inviting[$i->organization_id]->publicName(),
                        'branding' => $inviting[$i->organization_id]->branding(),
                    ],
                    'role' => ['name' => $i->role->name],
                    'expires_at' => $i->expires_at->toIso8601String(),
                ])->values(),
        ]]);
    }
}
