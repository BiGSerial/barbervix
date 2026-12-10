<?php

namespace App\Console\Commands;

use App\Actions\Fiscal\TransmitNfse;
use App\Jobs\SubmitNfse;
use App\Models\NfseDocument;
use App\Models\NfseEvent;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Resolve DPS sem resposta, filas paradas e cancelamentos pendentes (consulta antes de reenviar). */
final class NfseRecover extends Command
{
    protected $signature = 'barbervix:nfse-recover';

    protected $description = 'Consulta no Sistema Nacional as NFS-e sem resposta e retoma filas paradas';

    public function handle(TenantContext $context): int
    {
        if (! config('fiscal.nfse.transmission_enabled')) {
            $this->info('Transmissão de NFS-e desligada.');

            return self::SUCCESS;
        }
        $count = 0;
        Tenancy::each(function () use ($context, &$count) {
            $stale = now()->subSeconds(TransmitNfse::SETTLE_SECONDS);
            [$docs, $queued, $events] = $context->withoutTenancy(fn () => [
                NfseDocument::query()->where(fn ($q) => $q->where('status', NfseDocument::UNKNOWN)
                    ->orWhere(fn ($q) => $q->where('status', NfseDocument::SUBMITTING)->where('submitted_at', '<', $stale)))
                    ->where('attempts', '<=', TransmitNfse::MAX_ATTEMPTS)->limit(100)->get(['id', 'organization_id']),
                NfseDocument::query()->where('status', NfseDocument::QUEUED)->where('updated_at', '<', now()->subMinutes(10))->limit(100)->get(['id', 'organization_id']),
                NfseEvent::query()->whereIn('status', ['pending', 'unknown'])->where('updated_at', '<', $stale)->limit(100)->get(['id', 'organization_id']),
            ]);
            foreach ($queued as $d) {
                SubmitNfse::dispatch($d->organization_id, $d->id);
            }
            $orgs = Organization::query()->whereIn('id', $docs->pluck('organization_id')->merge($events->pluck('organization_id'))->unique())->get()->keyBy('id');
            foreach ($docs as $d) {
                $context->asOrganization($orgs[$d->organization_id], fn () => app(TransmitNfse::class)->recover($d->id));
                $count++;
            }
            foreach ($events as $e) {
                $context->asOrganization($orgs[$e->organization_id], fn () => app(TransmitNfse::class)->sendEvent($e->id));
            }
        });
        $this->info("{$count} NFS-e consultada(s).");

        return self::SUCCESS;
    }
}
