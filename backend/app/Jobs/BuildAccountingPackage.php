<?php

namespace App\Jobs;

use App\Domain\Accounting\PackageBuilder;
use App\Models\AccountingExport;
use App\Models\Organization;
use App\Models\PeriodClosing;
use App\Models\PeriodClosingDataset;
use App\Models\PeriodClosingVersion;
use App\Exceptions\BusinessRuleException;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use App\Support\PrivateStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Gera o pacote do contador (1.31) em job isolado: reconstitui a barbearia pelo id (falha fechada:
 * sem organização ou sem exportação, não faz nada), monta o ZIP e registra o resultado.
 */
final class BuildAccountingPackage implements ShouldQueue
{
    use Queueable;

    /** Motivos de falha que podem ir para a tela (os demais viram só o nome da classe). */
    private const KNOWN = ['closing_changed', 'closing_dataset_missing', 'closing_dataset_tampered', 'zip_manifest_mismatch', 'storage_unavailable'];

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
                $built = null;
                try {
                    $closing = PeriodClosing::query()->whereKey($export->closing_id)->firstOrFail();
                    $version = PeriodClosingVersion::query()->whereKey($export->closing_version_id)->firstOrFail();
                    if (! $closing->locked() || $closing->current_version_id !== $version->id) {
                        throw new RuntimeException('closing_changed'); // reaberto ou nova versão: não gera
                    }
                    $dataset = PeriodClosingDataset::query()->where('closing_version_id', $version->id)->first()
                        ?? throw new RuntimeException('closing_dataset_missing'); // versão anterior aos dados congelados
                    $built = PackageBuilder::build($org, $version, $dataset->payload(), $export->id, $export->include_counterparty_documents);

                    // Reabertura durante a geração: confere de novo, com a linha do mês travada, antes de liberar.
                    DB::transaction(function () use ($export, $version, $built) {
                        $closing = PeriodClosing::query()->whereKey($export->closing_id)->lockForUpdate()->firstOrFail();
                        $current = AccountingExport::query()->whereKey($export->id)->lockForUpdate()->firstOrFail();
                        if (! $closing->locked() || $closing->current_version_id !== $version->id || $current->status !== 'running') {
                            throw new RuntimeException('closing_changed');
                        }
                        $current->forceFill(['status' => 'ready', 'path' => $built['path'], 'size_bytes' => $built['size'], 'sha256' => $built['sha256'],
                            'manifest' => $built['manifest'], 'ready_at' => now()])->save();
                    });
                } catch (Throwable $e) {
                    if ($built !== null) {
                        try {
                            PrivateStorage::disk()->delete($built['path']);
                        } catch (Throwable) {
                            Log::warning('Não foi possível limpar pacote incompleto do contador', ['organization_id' => $org->id, 'export_id' => $export->id]);
                        }
                    }
                    $errorCode = $e instanceof BusinessRuleException ? $e->errorCode : $e->getMessage();
                    $known = in_array($errorCode, self::KNOWN, true);
                    Log::error('Falha ao gerar pacote do contador', ['organization_id' => $org->id, 'export_id' => $export->id, 'error' => $known ? $errorCode : $e::class]);
                    AccountingExport::query()->whereKey($export->id)->update(['status' => 'failed', 'path' => null,
                        'error' => mb_substr($known ? $errorCode : class_basename($e), 0, 120), 'updated_at' => now()]);
                }
            } finally {
                $context->clear();
            }
        });
    }
}
