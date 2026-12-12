<?php

namespace App\Console\Commands;

use App\Actions\Platform\ManageInvoices;
use App\Domain\Billing\BillingStatus;
use App\Models\Subscription;
use Illuminate\Console\Command;

/** 1.38 (F1): gera a cobrança do mês de cada assinatura (não duplica). */
final class BillingGenerate extends Command
{
    protected $signature = 'barbervix:billing-generate';

    protected $description = 'Gera as cobranças do mês das barbearias com plano';

    public function handle(ManageInvoices $invoices): int
    {
        $month = BillingStatus::today();
        $created = 0;
        Subscription::query()->with('plan')->whereHas('organization', fn ($q) => $q->where('demo', false))->orderBy('id')
            ->each(function (Subscription $s) use ($invoices, $month, &$created) {
                $invoice = $invoices->generate($s, $month);
                $created += $invoice !== null && $invoice->wasRecentlyCreated ? 1 : 0;
            });
        $this->info("Cobranças novas: {$created}.");

        return self::SUCCESS;
    }
}
