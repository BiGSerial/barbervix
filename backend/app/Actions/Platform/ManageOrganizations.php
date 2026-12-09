<?php

namespace App\Actions\Platform;

use App\Actions\Demo\RestoreDemo;
use App\Actions\Organizations\CreateOrganization;
use App\Domain\Organizations\Features;
use App\Exceptions\BusinessRuleException;
use App\Jobs\ProvisionTenant;
use App\Models\Organization;
use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\Subdomain;
use App\Support\Tenancy\Tenancy;
use Illuminate\Validation\ValidationException;

/** Painel Vixforge (S3): cadastro e gestão das barbearias no registro central. */
final class ManageOrganizations
{
    public const RESERVE_DAYS = 90;

    public function __construct(private readonly CreateOrganization $create, private readonly RestoreDemo $restore) {}

    /**
     * P1/P2.
     *
     * @return array{organization: Organization, temporary_password: string|null}
     */
    public function create(User $actor, string $name, string $ownerName, string $ownerEmail, string $subdomain, bool $demo = false): array
    {
        $this->assertSubdomain($subdomain, null);
        $result = ($this->create)($name, $ownerName, $ownerEmail, $subdomain, $demo);
        if ($demo && ! Tenancy::enabled()) {
            ($this->restore)($result['organization'], $actor); // banco único: o cenário entra agora (com bancos separados, o job faz)
        }
        PlatformAdmin::audit($actor, 'platform.organization_created', $result['organization']->id, [
            'name' => $name, 'subdomain' => Subdomain::normalize($subdomain), 'owner_account' => $result['temporary_password'] === null ? 'existente' : 'nova', 'demo' => $demo,
        ]);

        return ['organization' => $result['organization']->refresh(), 'temporary_password' => $result['temporary_password']];
    }

    /**
     * P5, P6, P7: endereço, chaves de recurso e limite de unidades.
     *
     * @param  array{subdomain?: string, unit_limit?: int|null, features?: array<string, bool>}  $data
     */
    public function update(User $actor, Organization $organization, array $data): Organization
    {
        return Tenancy::centralDb()->transaction(function () use ($actor, $organization, $data) {
            $org = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $changes = [];

            if (isset($data['subdomain']) && Subdomain::normalize($data['subdomain']) !== $org->subdomain) {
                $new = Subdomain::normalize($data['subdomain']);
                $this->assertSubdomain($new, $org);
                $reserved = Tenancy::centralDb()->table('reserved_subdomains');
                $reserved->where('subdomain', $new)->where('organization_id', $org->id)->delete(); // voltar para um antigo
                if ($org->subdomain !== null) {
                    Tenancy::centralDb()->table('reserved_subdomains')->upsert([[
                        'subdomain' => $org->subdomain, 'organization_id' => $org->id, 'until' => now()->addDays(self::RESERVE_DAYS),
                    ]], ['subdomain'], ['organization_id', 'until']);
                }
                $changes['subdomain'] = [$org->subdomain, $new];
                $org->subdomain = $new;
            }
            if (array_key_exists('unit_limit', $data) && $data['unit_limit'] !== $org->unit_limit) {
                $changes['unit_limit'] = [$org->unit_limit, $data['unit_limit']];
                $org->unit_limit = $data['unit_limit'];
            }
            if (isset($data['features'])) {
                $current = $org->features ?? [];
                foreach (array_intersect_key($data['features'], Features::DEFAULTS) as $key => $on) {
                    if (Features::enabled($org, $key) !== $on) {
                        $changes['feature.'.$key] = [! $on, $on];
                    }
                    $current[$key] = (bool) $on;
                }
                $org->features = $current;
            }
            if ($changes !== []) {
                $org->save();
                PlatformAdmin::audit($actor, 'platform.organization_updated', $org->id, $changes);
            }

            return $org;
        });
    }

    /** P4. */
    public function suspend(User $actor, Organization $organization, string $reason): Organization
    {
        return Tenancy::centralDb()->transaction(function () use ($actor, $organization, $reason) {
            $org = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            if ($org->status === Organization::STATUS_SUSPENDED) {
                throw new BusinessRuleException('organization_already_suspended', 'Esta barbearia já está suspensa.', 409);
            }
            $org->forceFill(['status' => Organization::STATUS_SUSPENDED, 'suspension_reason' => $reason, 'suspended_at' => now()])->save();
            PlatformAdmin::audit($actor, 'platform.organization_suspended', $org->id, ['motivo' => $reason]);

            return $org;
        });
    }

    public function reactivate(User $actor, Organization $organization): Organization
    {
        return Tenancy::centralDb()->transaction(function () use ($actor, $organization) {
            $org = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            if ($org->status !== Organization::STATUS_SUSPENDED) {
                throw new BusinessRuleException('organization_not_suspended', 'Esta barbearia não está suspensa.', 409);
            }
            $org->forceFill(['status' => Organization::STATUS_ACTIVE, 'suspension_reason' => null, 'suspended_at' => null])->save();
            PlatformAdmin::audit($actor, 'platform.organization_reactivated', $org->id);

            return $org;
        });
    }

    /** P3: repete a criação do banco (o job só refaz o que falta). */
    public function retryProvision(User $actor, Organization $organization): Organization
    {
        $org = $organization->refresh();
        if ($org->db_status !== 'failed') {
            throw new BusinessRuleException('provision_not_failed', 'A criação do banco desta barbearia não falhou.', 409);
        }
        $org->forceFill(['db_status' => 'provisioning', 'provision_error' => null])->save();
        PlatformAdmin::audit($actor, 'platform.provision_retried', $org->id);
        try {
            ProvisionTenant::dispatch($org->id);
        } catch (\Throwable) {
            // fila síncrona (desenvolvimento): o próprio job já gravou "Falhou" e o motivo
        }

        return $org->refresh();
    }

    /** S4, D2: restaurar a demonstração pelo painel. */
    public function restoreDemo(User $actor, Organization $organization): Organization
    {
        if (! Tenancy::available($organization)) {
            throw new BusinessRuleException('demo_restoring', 'O banco desta demonstração ainda não está pronto.', 409);
        }

        return ($this->restore)($organization, $actor);
    }

    private function assertSubdomain(string $subdomain, ?Organization $except): void
    {
        $problem = Subdomain::problem($subdomain, $except);
        if ($problem !== null) {
            throw ValidationException::withMessages(['subdomain' => [$problem]]);
        }
    }
}
