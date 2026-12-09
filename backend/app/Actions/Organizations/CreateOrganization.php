<?php

namespace App\Actions\Organizations;

use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cria uma organização com os perfis padrão e seu primeiro proprietário.
 * Na Etapa 1 só é acionada por comando de plataforma (não há cadastro público).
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
    public function __invoke(string $name, string $ownerName, string $ownerEmail): array
    {
        return DB::transaction(function () use ($name, $ownerName, $ownerEmail) {
            $organization = Organization::create([
                'name' => $name,
                'slug' => $this->uniqueSlug($name),
                'status' => Organization::STATUS_ACTIVE,
            ]);

            $this->context->set($organization, null);

            try {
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

                $membership = Membership::create([
                    'user_id' => $owner->id,
                    'role_id' => $roles[SystemRole::Owner->value]->id,
                    'all_units' => true,
                    'status' => Membership::STATUS_ACTIVE,
                ]);

                $this->audit->record('organization.created', $organization, null, ['name' => $name]);
                $this->audit->record('member.created', $membership, null, [
                    'user_id' => $owner->id, 'role' => SystemRole::Owner->value, 'all_units' => true,
                ]);
            } finally {
                $this->context->clear();
            }

            return ['organization' => $organization, 'owner' => $owner, 'temporary_password' => $temporaryPassword];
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
