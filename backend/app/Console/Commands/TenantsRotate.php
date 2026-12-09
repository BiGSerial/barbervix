<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Support\Tenancy\EncryptedTenantCredentials;
use App\Support\Tenancy\TenantCredentials;
use App\Support\Tenancy\TenantDatabase;
use Illuminate\Console\Command;

/** Troca a senha dos bancos (ou recifra tudo com a chave nova, --rekey). ADR-0009. */
final class TenantsRotate extends Command
{
    protected $signature = 'barbervix:tenants-rotate {organization? : só esta barbearia (id)} {--rekey : recifrar com a chave nova}';

    protected $description = 'Rotaciona as senhas dos bancos das barbearias ou a chave que as cifra';

    public function handle(TenantDatabase $databases, TenantCredentials $credentials): int
    {
        if ($this->option('rekey')) {
            if (! $credentials instanceof EncryptedTenantCredentials) {
                $this->error('A rotação de chave só vale para credenciais cifradas no banco central.');

                return self::FAILURE;
            }
            $this->info($credentials->rekey().' senha(s) recifradas.');

            return self::SUCCESS;
        }
        $orgs = Organization::query()->where('db_status', 'ready')->when($this->argument('organization'), fn ($q, $id) => $q->whereKey($id))->get();
        foreach ($orgs as $org) {
            $databases->rotate($org);
        }
        $this->info(count($orgs).' senha(s) trocadas.');

        return self::SUCCESS;
    }
}
