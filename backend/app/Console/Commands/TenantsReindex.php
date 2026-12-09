<?php

namespace App\Console\Commands;

use App\Models\MemberInvitation;
use App\Models\Membership;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenancyIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Refaz o índice central de vínculos e convites a partir do banco de cada barbearia (ADR-0008):
 * corrige o índice se uma gravação no central falhou depois da transação da barbearia.
 */
final class TenantsReindex extends Command
{
    protected $signature = 'barbervix:tenants-reindex';

    protected $description = 'Refaz o índice central de vínculos e convites';

    public function handle(TenantContext $context): int
    {
        $total = 0;
        Tenancy::each(function ($org) use ($context, &$total) {
            $context->withoutTenancy(function () use ($org, &$total) {
                $memberships = Membership::query()->when($org, fn ($q) => $q->where('organization_id', $org?->id))->get();
                $memberships->each(fn (Membership $m) => TenancyIndex::membership($m));
                $invitations = MemberInvitation::query()->when($org, fn ($q) => $q->where('organization_id', $org?->id))->get();
                $invitations->each(fn (MemberInvitation $i) => TenancyIndex::invitation($i));

                // Some do índice o que não existe mais no banco da barbearia.
                $central = Tenancy::centralDb();
                $central->table('organization_user')->when($org, fn ($q) => $q->where('organization_id', $org?->id))
                    ->whereNotIn('membership_id', $memberships->pluck('id'))->delete();
                $central->table('invitation_index')->when($org, fn ($q) => $q->where('organization_id', $org?->id))
                    ->whereNotIn('invitation_id', $invitations->pluck('id'))->delete();
                $total += $memberships->count();
            });
        });
        $this->info("{$total} vínculo(s) indexados.");

        return self::SUCCESS;
    }
}
