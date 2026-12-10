<?php

namespace App\Console\Commands;

use App\Actions\Documents\ManageDocuments;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Remove do disco documentos com retenção vencida e descartados após a carência (1.27). Idempotente. */
final class DocumentsPurge extends Command
{
    protected $signature = 'barbervix:documents-purge';

    protected $description = 'Remove arquivos de documentos com retenção vencida';

    public function handle(ManageDocuments $documents, TenantContext $context): int
    {
        $total = 0;
        Tenancy::each(function () use ($documents, $context, &$total) {
            $total += $context->withoutTenancy(fn () => $documents->purge());
        });
        $this->info("{$total} arquivo(s) removido(s).");

        return self::SUCCESS;
    }
}
