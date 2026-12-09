<?php

namespace App\Console\Commands;

use App\Actions\Demo\RestoreDemo;
use App\Models\Organization;
use Illuminate\Console\Command;

/** Restaura as barbearias de demonstração (S4). Só as marcadas como demonstração no cadastro. */
final class DemoRestore extends Command
{
    protected $signature = 'barbervix:demo-restore {organization? : só esta barbearia (id)}';

    protected $description = 'Restaura as barbearias de demonstração com o cenário de hoje';

    public function handle(RestoreDemo $restore): int
    {
        $orgs = Organization::query()->where('demo', true)->whereIn('db_status', ['ready', 'shared'])
            ->when($this->argument('organization'), fn ($q, $id) => $q->whereKey($id))->get();
        foreach ($orgs as $org) {
            $restore($org, null);
            $this->line("ok    {$org->name}");
        }
        $this->info(count($orgs).' demonstração(ões) restaurada(s).');

        return self::SUCCESS;
    }
}
