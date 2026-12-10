<?php

namespace App\Jobs;

use App\Domain\Accounting\PackageBuilder;
use App\Domain\Closing\ClosingScope;
use App\Models\AccountingExport;
use App\Models\FiscalEntity;
use App\Models\Organization;
use App\Models\PeriodClosing;
use App\Models\PeriodClosingVersion;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gera o pacote do contador (1.31) em job isolado: reconstitui a barbearia pelo id (falha fechada:
 * sem organização ou sem exportação, não faz nada), monta o ZIP e registra o resultado.
 */
final class BuildAccountingPackage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly string $organizationId, public readonly string $exportId) {}

    public function handle(TenantContext $context): void
    {
        $org = Organization::query()->whereKey($this->organizationId)->first();
        if ($org === null) {
            return;
        }
        Tenancy::run($org, function () use ($org, $context) {
            $context->set($org, null);
            try {
                $export = AccountingExport::query()->whereKey($this->exportId)->first();
                if ($export === null || $export->status !== 'queued') {
                    return;
                }
                $export->forceFill(['status' => 'running'])->save();
                try {
                    $closing = PeriodClosing::query()->whereKey($export->closing_id)->firstOrFail();
                    $version = PeriodClosingVersion::query()->whereKey($export->closing_version_id)->firstOrFail();
                    if (! $closing->locked() || $closing->current_version_id !== $version->id) {
                        throw new \RuntimeException('closing_changed'); // reaberto ou nova versão: não gera de dados em mudança
                    }
                    $entity = $closing->fiscal_entity_id !== null ? FiscalEntity::query()->whereKey($closing->fiscal_entity_id)->first() : null;
                    $built = PackageBuilder::build($org, ClosingScope::for($entity, $closing->competence->format('Y-m')), $version, $export->id);
                    $export->forceFill(['status' => 'ready', 'path' => $built['path'], 'size_bytes' => $built['size'], 'sha256' => $built['sha256'],
                        'manifest' => $built['manifest'], 'ready_at' => now()])->save();
                } catch (Throwable $e) {
                    Log::error('Falha ao gerar pacote do contador', ['organization_id' => $org->id, 'export_id' => $export->id, 'error' => $e::class]);
                    $export->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage() === 'closing_changed' ? 'closing_changed' : class_basename($e), 0, 120)])->save();
                }
            } finally {
                $context->clear();
            }
        });
    }
}
