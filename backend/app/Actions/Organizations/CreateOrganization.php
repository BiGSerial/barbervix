<?php

namespace App\Actions\Organizations;

use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use App\Domain\Ledger\ChartOfAccounts;
use App\Jobs\ProvisionTenant;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\Subdomain;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cria uma organização com os perfis padrão e seu primeiro proprietário.
 * Na Etapa 1 só é acionada por comando de plataforma (não há cadastro público).
 *
 * Com banco por barbearia (ADR-0008), o central recebe o registro e a conta do dono; o job de
 * provisionamento cria o banco e depois chama seed() lá dentro. No banco único, tudo na mesma transação.
 */
final class CreateOrganization
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{organization: Organization, owner: User, temporary_password: string|null}
     */
    public function __invoke(string $name, string $ownerName, string $ownerEmail, ?string $subdomain = null, bool $demo = false): array
    {
        $result = Tenancy::centralDb()->transaction(function () use ($name, $ownerName, $ownerEmail, $subdomain, $demo) {
            $slug = $this->uniqueSlug($name);
            $organization = Organization::create([
                'name' => $name,
                'slug' => $slug,
                'status' => Organization::STATUS_ACTIVE,
            ]);
            $organization->forceFill([
                'subdomain' => $subdomain !== null ? Subdomain::normalize($subdomain) : (Subdomain::problem($slug) === null ? $slug : null),
                'db_status' => Tenancy::enabled() ? 'provisioning' : 'shared',
                'demo' => $demo, // S4, D1: só no cadastro
            ])->save();

            $temporaryPassword = null;
            $owner = User::findByEmail($ownerEmail);
            if (! $owner) {
                $temporaryPassword = Str::password(16, symbols: false);
                $owner = User::create([
                    'name' => $ownerName,
                    'email' => $ownerEmail,
                    'password' => $temporaryPassword,
                    'must_change_password' => true,
                    'status' => User::STATUS_ACTIVE,
                ]);
            }

            if (Tenancy::enabled()) {
                $organization->forceFill(['provision_owner_id' => $owner->id])->save();
            } else {
                $this->seed($organization, $owner);
            }

            return ['organization' => $organization, 'owner' => $owner, 'temporary_password' => $temporaryPassword];
        });

        if (Tenancy::enabled()) {
            try {
                ProvisionTenant::dispatch($result['organization']->id, $result['owner']->id);
            } catch (Throwable $e) {
                report($e); // fila síncrona: o job já gravou "Falhou" e o motivo; o painel oferece tentar de novo
            }
        }

        return $result;
    }

    /** Dados iniciais no banco da barbearia: perfis, categorias e o vínculo do dono. Pode ser repetido. */
    public function seed(Organization $organization, User $owner): void
    {
        DB::transaction(function () use ($organization, $owner) {
            if (Tenancy::enabled()) {
                // Cópia do registro só para as chaves estrangeiras; quem vale é o central.
                DB::table('organizations')->insertOrIgnore([
                    'id' => $organization->id, 'name' => $organization->name, 'slug' => $organization->slug,
                    'status' => Organization::STATUS_ACTIVE, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $this->context->set($organization, null);
            try {
                if (Role::query()->exists()) {
                    return; // já semeada
                }
                $roles = [];
                foreach (SystemRole::cases() as $systemRole) {
                    $roles[$systemRole->value] = Role::create([
                        'key' => $systemRole->value,
                        'name' => $systemRole->label(),
                        'is_system' => true,
                        'permissions' => array_map(fn (Permission $p) => $p->value, $systemRole->permissions()),
                    ]);
                }

                ProductCategory::createDefaults(); // 1.20b: Bar, Loja e Insumo
                ChartOfAccounts::seedDefaults(); // 1.24b: plano de contas gerencial

                $membership = Membership::create([
                    'user_id' => $owner->id,
                    'role_id' => $roles[SystemRole::Owner->value]->id,
                    'all_units' => true,
                    'status' => Membership::STATUS_ACTIVE,
                ]);

                $this->audit->record('organization.created', $organization, null, ['name' => $organization->name]);
                $this->audit->record('member.created', $membership, null, [
                    'user_id' => $owner->id, 'role' => SystemRole::Owner->value, 'all_units' => true,
                ]);
            } finally {
                $this->context->clear();
            }
        });
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 50, '') ?: 'org';
        $slug = $base;
        $i = 2;

        while (Organization::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
