<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Tenancy\TenantDatabase;
use Illuminate\Console\Command;
use Throwable;

/** Migrations em todos os bancos de barbearia prontos, um por vez; falha de um não para os outros. */
final class TenantsMigrate extends Command
{
    protected $signature = 'barbervix:tenants-migrate {organization? : só esta barbearia (id)}';

    protected $description = 'Roda as migrations nos bancos das barbearias (ADR-0008)';

    public function handle(TenantDatabase $databases): int
    {
        $orgs = Organization::query()->where('db_status', 'ready')
            ->when($this->argument('organization'), fn ($q, $id) => $q->whereKey($id))->orderBy('created_at')->get();
        $failed = 0;
        foreach ($orgs as $org) {
            try {
                $databases->migrate($org);
                $this->line("ok    {$org->id}");
            } catch (Throwable $e) {
                $failed++;
                $this->error("falha {$org->id}: ".$e::class);
                report($e);
            }
        }
        $this->info(count($orgs).' banco(s), '.$failed.' com falha.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
