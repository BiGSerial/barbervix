<?php

namespace App\Console\Commands;

use App\Actions\Fiscal\SyncNfseDistribution;
use App\Models\FiscalCertificate;
use App\Models\FiscalEntity;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Busca no ADN, por NSU, os documentos em que cada empresa figura. */
final class NfseDistribution extends Command
{
    protected $signature = 'barbervix:nfse-distribution';

    protected $description = 'Sincroniza a distribuição de NFS-e (ADN) por NSU';

    public function handle(TenantContext $context): int
    {
        if (! config('fiscal.nfse.transmission_enabled')) {
            $this->info('Transmissão de NFS-e desligada.');

            return self::SUCCESS;
        }
        $total = 0;
        Tenancy::each(function () use ($context, &$total) {
            $entities = $context->withoutTenancy(fn () => FiscalEntity::query()
                ->whereIn('id', FiscalCertificate::query()->where('status', FiscalCertificate::ACTIVE)->select('fiscal_entity_id'))->get());
            $orgs = Organization::query()->whereIn('id', $entities->pluck('organization_id')->unique())->get()->keyBy('id');
            foreach ($entities as $e) {
                $total += $context->asOrganization($orgs[$e->organization_id], fn () => app(SyncNfseDistribution::class)->sync($e)['received']);
            }
        });
        $this->info("{$total} documento(s) recebido(s).");

        return self::SUCCESS;
    }
}
