<?php

namespace App\Console\Commands;

use App\Models\AccountingExport;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Remove pacotes do contador vencidos (1.31). Podem ser gerados de novo a partir da versão encerrada. */
final class ExportsPurge extends Command
{
    protected $signature = 'barbervix:exports-purge';

    protected $description = 'Remove pacotes do contador vencidos';

    public function handle(TenantContext $context): int
    {
        $total = 0;
        Tenancy::each(function () use ($context, &$total) {
            $total += $context->withoutTenancy(function () {
                $n = 0;
                AccountingExport::query()->whereIn('status', ['ready', 'failed'])->where('expires_at', '<', now())->each(function (AccountingExport $e) use (&$n) {
                    if ($e->path !== null) {
                        Storage::disk(AccountingExport::DISK)->delete($e->path);
                    }
                    $e->forceFill(['status' => 'expired', 'path' => null])->save();
                    $n++;
                });

                return $n;
            });
        });
        $this->info("{$total} pacote(s) removido(s).");

        return self::SUCCESS;
    }
}
