<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\BillingStatus;
use App\Domain\Navigation\Screen;
use App\Domain\Preferences\UserPreferences;
use App\Http\Controllers\Controller;
use App\Models\MemberInvitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Unit;
use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\HostScope;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenancyIndex;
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

        // Índice central diz em quais barbearias procurar (ADR-0008); o vínculo é conferido no banco de cada uma.
        $organizations = Organization::query()
            ->whereIn('id', TenancyIndex::organizationsOf($user))
            ->where('status', Organization::STATUS_ACTIVE)
            ->orderBy('created_at')
            ->get()
            ->filter(fn (Organization $o) => Tenancy::available($o) && HostScope::allowsOrganization($o)); // H6

        $result = $organizations->map(fn (Organization $organization) => Tenancy::run($organization, function () use ($organization, $user, $context, $preferences) {
            $m = $context->withoutTenancy(fn () => Membership::query()->withoutGlobalScope('organization')
                ->with(['role', 'units'])
                ->where('organization_id', $organization->id)
                ->where('user_id', $user->id)
                ->where('status', Membership::STATUS_ACTIVE)
                ->first());
            if ($m === null) {
                return null;
            }
            $units = $m->all_units
                ? $context->withoutTenancy(fn () => Unit::query()
                    ->where('organization_id', $m->organization_id)
                    ->where('status', Unit::STATUS_ACTIVE)
                    ->orderBy('name')->get())
                : $m->units->where('status', Unit::STATUS_ACTIVE)->sortBy('name');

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
                    'section_label' => $s->sectionLabel(),
                ], Screen::availableTo($m)),
                'start_path' => $start?->path(),
                'membership_id' => $m->id,
                // S4: barbearia de demonstração; só o proprietário pode restaurar
                'demo' => $organization->demo ? [
                    'restored_at' => $organization->demo_restored_at?->toIso8601String(),
                    'can_restore' => $m->role->key === 'owner',
                ] : null,
                // 1.38 (S6): aviso de mensalidade (dono no aviso; todos no só leitura), sem valor.
                'billing_notice' => BillingStatus::of($organization)->notice($m->role->key === 'owner'),
                'role' => ['key' => $m->role->key, 'name' => $m->role->name],
                'permissions' => $m->role->permissions,
                'all_units' => $m->all_units,
                'units' => $units->map(fn (Unit $u) => [
                    'id' => $u->id, 'name' => $u->name, 'timezone' => $u->timezone,
                ])->values(),
            ];
        }))->filter()->values();

        // C18: convites pendentes e válidos para o e-mail desta pessoa, de qualquer barbearia.
        $pending = TenancyIndex::pendingInvitations((string) $user->email_hash);
        $inviting = Organization::query()
            ->whereIn('id', array_unique(array_values($pending)))
            ->where('status', Organization::STATUS_ACTIVE)
            ->get()->filter(fn (Organization $o) => Tenancy::available($o) && HostScope::allowsOrganization($o))->keyBy('id');
        $invitations = collect($pending)
            ->filter(fn (string $orgId) => $inviting->has($orgId))
            ->map(fn (string $orgId, string $invitationId) => Tenancy::run($inviting[$orgId], fn () => $context->withoutTenancy(
                fn () => MemberInvitation::query()->with('role')->whereKey($invitationId)
                    ->where('email_hash', $user->email_hash)
                    ->where('status', MemberInvitation::PENDING)
                    ->where('expires_at', '>', now())->first(),
            )))
            ->filter()->values();

        return response()->json(['data' => [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'must_change_password' => $user->must_change_password,
                // S3/H4: só mostra o atalho; o servidor confere em cada rota
                'platform_admin' => PlatformAdmin::is($user) && HostScope::allowsPlatform(),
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
