<?php

namespace App\Console\Commands;

use App\Domain\Billing\BillingStatus;
use App\Domain\Usage\UsageMeter;
use App\Domain\Usage\UsageSnapshot;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use Illuminate\Console\Command;

/**
 * 1.38 (U7): copia os contadores de consumo do cache para organization_usage_daily (hoje e ontem,
 * valor absoluto: rodar de novo não soma em dobro) e, com --snapshot, tira o retrato do dia.
 */
final class UsageCollect extends Command
{
    protected $signature = 'barbervix:usage-collect {--snapshot : também mede armazenamento, banco e uso do produto}';

    protected $description = 'Copia o consumo das barbearias para o painel BarberVix';

    public function handle(): int
    {
        $today = BillingStatus::today();
        $days = [$today->subDay()->toDateString(), $today->toDateString()];
        $failed = 0;
        Organization::query()->whereIn('db_status', ['ready', 'shared'])->orderBy('id')->each(function (Organization $org) use ($days, $today, &$failed) {
            foreach ($days as $day) {
                $values = [];
                foreach (UsageMeter::COUNTERS as $counter) {
                    $values[$counter] = UsageMeter::read($org->id, $day, $counter);
                }
                $existing = Tenancy::centralDb()->table('organization_usage_daily')->where('organization_id', $org->id)->where('day', $day)->first();
                if ($existing === null && array_sum($values) === 0 && $day !== $today->toDateString()) {
                    continue;
                }
                // Contador do cache perdido (reinício): não apaga o que já estava copiado.
                foreach ($values as $counter => $value) {
                    $values[$counter] = max($value, (int) ($existing->{$counter} ?? 0));
                }
                Tenancy::centralDb()->table('organization_usage_daily')->updateOrInsert(['organization_id' => $org->id, 'day' => $day], $values);
            }
            if ($this->option('snapshot')) {
                try {
                    Tenancy::centralDb()->table('organization_usage_daily')->updateOrInsert(
                        ['organization_id' => $org->id, 'day' => $today->toDateString()], UsageSnapshot::take($org, $today));
                } catch (\Throwable $e) {
                    $failed++;
                    report($e);
                }
            }
        });
        Tenancy::centralDb()->table('organization_usage_daily')
            ->where('day', '<', $today->subDays((int) config('billing.usage_retention_days'))->toDateString())->delete();
        if ($failed > 0) {
            $this->warn("Retrato não tirado em {$failed} barbearia(s); ver o log.");
        }

        return self::SUCCESS;
    }
}
