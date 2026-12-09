<?php

namespace App\Console\Commands;

use App\Domain\Finance\RecurringGenerator;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Gera as contas do mês dos gastos fixos de todas as barbearias (financeiro F10). Idempotente. */
final class FinanceRecurring extends Command
{
    protected $signature = 'barbervix:finance-recurring';

    protected $description = 'Gera as contas do mês dos gastos fixos';

    public function handle(RecurringGenerator $generator, TenantContext $context): int
    {
        $total = 0;
        Tenancy::each(function () use ($generator, $context, &$total) {
            $total += $context->withoutTenancy(fn () => $generator->generate());
        });
        $this->info("{$total} conta(s) gerada(s).");

        return self::SUCCESS;
    }
}
