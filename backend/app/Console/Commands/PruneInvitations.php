<?php

namespace App\Console\Commands;

use App\Models\MemberInvitation;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Retenção (LGPD, C19): apaga convites encerrados há mais de 30 dias.
 * O que aconteceu continua na auditoria, sem e-mail.
 */
final class PruneInvitations extends Command
{
    public const KEEP_DAYS = 30;

    protected $signature = 'barbervix:prune-invitations';

    protected $description = 'Apaga convites de equipe encerrados há mais de 30 dias.';

    public function handle(TenantContext $context): int
    {
        $limit = now()->subDays(self::KEEP_DAYS);

        $deleted = 0;
        Tenancy::each(function () use ($context, $limit, &$deleted) {
            $deleted += $context->withoutTenancy(fn () => MemberInvitation::query()
                ->where(function ($q) use ($limit) {
                    // Encerrados (aceito, recusado, cancelado, vencido marcado)…
                    $q->where(fn ($q) => $q->where('status', '!=', MemberInvitation::PENDING)->where('closed_at', '<', $limit))
                        // …e pendentes que venceram há mais de 30 dias sem ninguém olhar.
                        ->orWhere(fn ($q) => $q->where('status', MemberInvitation::PENDING)->where('expires_at', '<', $limit));
                })
                ->delete());
        });

        $this->info("Convites apagados: {$deleted}.");

        return self::SUCCESS;
    }
}
