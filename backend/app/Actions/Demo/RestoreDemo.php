<?php

namespace App\Actions\Demo;

use App\Actions\Organizations\CreateOrganization;
use App\Audit\AuditLogger;
use App\Domain\Access\SystemRole;
use App\Domain\Branding\BrandPalette;
use App\Domain\Branding\ThemePresets;
use App\Domain\Demo\DemoScenario;
use App\Domain\Demo\OrganizationWiper;
use App\Exceptions\BusinessRuleException;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Restaura a barbearia de demonstração (S4): apaga toda a operação e recria o cenário relativo a
 * agora, numa transação só (se algo falhar, a demonstração fica como estava). D1–D8.
 */
final class RestoreDemo
{
    public function __construct(
        private readonly OrganizationWiper $wiper,
        private readonly CreateOrganization $create,
        private readonly DemoScenario $scenario,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
    ) {}

    public function __invoke(Organization $organization, ?User $actor, ?CarbonImmutable $now = null): Organization
    {
        $org = Organization::query()->findOrFail($organization->id);
        if (! $org->demo) {
            throw new BusinessRuleException('not_demo', 'Esta barbearia não é de demonstração.', 404);
        }
        $lock = Cache::lock('demo-restore:'.$org->id, 600);
        if (! $lock->get()) {
            throw new BusinessRuleException('demo_restoring', 'A demonstração já está sendo restaurada. Aguarde.', 409);
        }
        @set_time_limit(300);
        $broadcast = config('broadcasting.default');
        config(['broadcasting.default' => 'null']); // sem centenas de avisos de tempo real no meio do caminho

        try {
            $owners = $this->owners($org);
            $logo = $org->logo_path;
            // 1.35: imagens das promoções e fotos de clientes somem com a operação apagada.
            $files = Tenancy::run($org, fn () => array_merge(
                DB::table('display_promotions')->where('organization_id', $org->id)->whereNotNull('image_path')->pluck('image_path')->all(),
                DB::table('clients')->where('organization_id', $org->id)->whereNotNull('photo_path')->pluck('photo_path')->all(),
            ));
            Tenancy::centralDb()->transaction(fn () => Tenancy::run($org, fn () => DB::transaction(function () use ($org, $owners, $actor, $now) {
                $this->wiper->wipe($org->id);
                $org->forceFill([
                    'display_name' => null, 'brand_color' => BrandPalette::DEFAULT_COLOR, 'logo_path' => null, 'logo_updated_at' => null,
                    'theme' => ThemePresets::DEFAULT, 'tv_theme' => 'dark', 'pricing' => null, 'demo_restored_at' => now(),
                ])->save();
                $this->create->seed($org, $owners[0]);
                $this->scenario->seed($org, $owners[0], $now);
                $this->context->set($org, null);
                try {
                    foreach (array_slice($owners, 1) as $other) { // demais proprietários voltam como estavam
                        Membership::create(['user_id' => $other->id, 'role_id' => Role::query()->where('key', SystemRole::Owner->value)->value('id'),
                            'all_units' => true, 'status' => Membership::STATUS_ACTIVE]);
                    }
                    $this->audit->record('demo.restored', $org, null, ['restaurada_por' => $actor === null ? 'Cadastro da demonstração' : $actor->name], actorUserId: $owners[0]->id);
                } finally {
                    $this->context->clear();
                }
            })));
            Tenancy::centralDb()->table('invitation_index')->where('organization_id', $org->id)->delete();
            Tenancy::centralDb()->table('organization_user')->where('organization_id', $org->id)
                ->whereNotIn('membership_id', Tenancy::run($org, fn () => DB::table('memberships')->where('organization_id', $org->id)->pluck('id')))->delete();
            PlatformAdmin::audit($actor, 'platform.demo_restored', $org->id);
            if ($logo !== null) {
                Storage::disk('local')->delete($logo);
            }
            if ($files !== []) {
                Storage::disk('local')->delete($files);
            }
        } finally {
            config(['broadcasting.default' => $broadcast]);
            $lock->release();
        }

        return $org->refresh();
    }

    /** @return non-empty-list<User> proprietários atuais (D4: a conta continua, com a mesma senha) */
    private function owners(Organization $org): array
    {
        $ids = Tenancy::run($org, fn () => DB::table('memberships as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.organization_id', $org->id)->where('r.key', SystemRole::Owner->value)->where('m.status', Membership::STATUS_ACTIVE)
            ->orderBy('m.created_at')->pluck('m.user_id')->all());
        $owners = array_values(User::query()->whereIn('id', $ids)->get()->sortBy(fn (User $u) => array_search($u->id, $ids, true))->all());
        if ($owners === []) {
            throw new BusinessRuleException('demo_without_owner', 'A demonstração está sem proprietário. Cadastre-a de novo pelo painel.', 409);
        }

        return $owners;
    }
}
