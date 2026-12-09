<?php

namespace App\Console\Commands;

use App\Models\TimeOffRequest;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Retenção (LGPD, T26): apaga pedidos de folga decididos ou cancelados 1 ano após o fim do período.
 * A folga aprovada continua na agenda (time_blocks); a auditoria guarda só tipo e datas.
 */
final class PruneTimeOffRequests extends Command
{
    protected $signature = 'barbervix:prune-time-off';

    protected $description = 'Apaga pedidos de folga encerrados há mais de 1 ano.';

    public function handle(TenantContext $context): int
    {
        $deleted = 0;
        Tenancy::each(function () use ($context, &$deleted) {
            $deleted += $context->withoutTenancy(fn () => TimeOffRequest::query()
                ->where('status', '!=', TimeOffRequest::PENDING)
                ->where('end_date', '<', now()->subYear()->toDateString())
                ->delete());
        });

        $this->info("Pedidos apagados: {$deleted}.");

        return self::SUCCESS;
    }
}
