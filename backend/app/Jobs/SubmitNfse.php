<?php

namespace App\Jobs;

use App\Actions\Fiscal\TransmitNfse;
use App\Models\Organization;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Transmite uma DPS assinada. Sem nova tentativa automática: falta de resposta vira "unknown". */
final class SubmitNfse implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $organizationId, public readonly string $documentId) {}

    public function handle(TenantContext $context): void
    {
        $org = Organization::query()->whereKey($this->organizationId)->first();
        if ($org === null) {
            return;
        }
        Tenancy::run($org, function () use ($org, $context) {
            $context->set($org, null);
            try {
                app(TransmitNfse::class)->submit($this->documentId);
            } finally {
                $context->clear();
            }
        });
    }
}
