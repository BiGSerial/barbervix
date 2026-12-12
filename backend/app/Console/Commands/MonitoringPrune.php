<?php

namespace App\Console\Commands;

use App\Support\Tenancy\Tenancy;
use Illuminate\Console\Command;

/** 1.40 (M7): apaga a linha do tempo dos e-mails mais antigos que o prazo de retenção. */
final class MonitoringPrune extends Command
{
    protected $signature = 'barbervix:monitoring-prune';

    protected $description = 'Apaga os registros de e-mail acompanhados fora do prazo';

    public function handle(): int
    {
        $days = max(7, (int) config('monitoring.mail_retention_days', 90));
        $n = Tenancy::centralDb()->table('mail_deliveries')->where('requested_at', '<', now()->subDays($days))->delete();
        $this->info("{$n} registros apagados.");

        return self::SUCCESS;
    }
}
