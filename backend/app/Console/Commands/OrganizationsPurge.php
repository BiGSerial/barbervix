<?php

namespace App\Console\Commands;

use App\Actions\Platform\DeleteOrganization;
use App\Models\Organization;
use Illuminate\Console\Command;

/** 1.39 (X3, X4): apaga de vez as barbearias cuja exclusão agendada venceu. */
final class OrganizationsPurge extends Command
{
    protected $signature = 'barbervix:organizations-purge';

    protected $description = 'Apaga de vez as barbearias com exclusão vencida';

    public function handle(DeleteOrganization $delete): int
    {
        $failed = 0;
        Organization::query()->whereNull('closed_at')->where('status', Organization::STATUS_SUSPENDED)
            ->whereNotNull('deletion_scheduled_for')->where('deletion_scheduled_for', '<=', now())->orderBy('deletion_scheduled_for')
            ->each(function (Organization $org) use ($delete, &$failed) {
                try {
                    $delete->purge($org);
                    $this->info("Barbearia {$org->id} excluída.");
                } catch (\Throwable $e) {
                    $failed++;
                    report($e);
                }
            });

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
