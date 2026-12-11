<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounting\ManageClosing;
use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Closing\ClosingScope;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Jobs\BuildAccountingPackage;
use App\Models\AccountingExport;
use App\Models\FiscalEntity;
use App\Models\PeriodClosing;
use App\Models\PeriodClosingDataset;
use App\Models\PeriodClosingVersion;
use App\Support\Tenancy\TenantContext;
use App\Support\PrivateStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\PrivateStorage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Pacote do contador (1.31): pedido, lista e download com link de validade curta. */
final class AccountingExportController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::AccountingExport);
        [$scope, $closing] = $this->closing($request);
        $exports = $closing === null ? collect() : AccountingExport::query()->where('closing_id', $closing->id)->orderByDesc('created_at')->limit(20)->get();

        return response()->json(['data' => $exports->map(fn (AccountingExport $e) => $this->present($e, $closing))->values(), 'meta' => [
            'can_request' => $closing !== null && $closing->locked() && $this->hasDataset($closing), 'scope' => $scope->label(),
            'can_include_documents' => $this->context->can(Permission::AccountingExportDocuments),
            'dataset_missing' => $closing !== null && $closing->locked() && ! $this->hasDataset($closing),
        ]]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizePermission(Permission::AccountingExport);
        $withDocuments = $request->boolean('include_counterparty_documents');
        if ($withDocuments) {
            // CPF/CNPJ de terceiros: só quem tem a permissão própria (padrão: proprietário), e auditado
            $this->authorizePermission(Permission::AccountingExportDocuments);
        }
        [$scope, $closing] = $this->closing($request);
        if ($closing === null || ! $closing->locked() || $closing->current_version_id === null) {
            throw new BusinessRuleException('closing_not_locked', 'O pacote sai do mês encerrado. Encerre o mês antes de gerar.', 409);
        }
        if (! $this->hasDataset($closing)) {
            throw new BusinessRuleException('closing_dataset_missing', 'Este encerramento é anterior aos dados congelados do pacote. Reabra e encerre o mês de novo para gerar.', 409);
        }
        $existing = AccountingExport::query()->where('closing_version_id', $closing->current_version_id)->where('include_counterparty_documents', $withDocuments)
            ->whereIn('status', ['queued', 'running', 'ready'])->where('expires_at', '>', now())->latest()->first();
        if ($existing !== null) {
            return response()->json(['data' => $this->present($existing, $closing)]);
        }
        $export = DB::transaction(function () use ($closing, $audit, $scope, $withDocuments) {
            $e = new AccountingExport(['closing_id' => $closing->id, 'closing_version_id' => $closing->current_version_id, 'version' => $closing->version,
                'status' => 'queued', 'requested_by' => auth()->id(), 'expires_at' => now()->addDays(AccountingExport::RETENTION_DAYS),
                'include_counterparty_documents' => $withDocuments]);
            $e->save();
            $audit->record('accounting.export_requested', $e, null, ['competence' => $scope->month->format('m/Y'), 'version' => $closing->version,
                'include_counterparty_documents' => $withDocuments]);
            BuildAccountingPackage::dispatch($this->context->organizationId(), $e->id)->afterCommit();

            return $e;
        });

        return response()->json(['data' => $this->present($export->fresh() ?? $export, $closing)], 201);
    }

    /** Download pelo link assinado (15 min) e com a sessão de quem tem `accounting.export`. Auditado. */
    public function download(string $export, AuditLogger $audit): StreamedResponse
    {
        $this->authorizePermission(Permission::AccountingExport);
        $e = AccountingExport::query()->whereKey($export)->first() ?? throw new NotFoundHttpException;
        $closing = PeriodClosing::query()->whereKey($e->closing_id)->firstOrFail();
        if (! $this->scopeOf($closing)->visibleTo($this->context) || ! $this->frozenVisible($closing) || $e->status !== 'ready' || $e->expires_at->isPast() || $e->path === null
            || ! PrivateStorage::disk()->exists($e->path)) {
            throw new NotFoundHttpException;
        }
        $audit->record('accounting.export_downloaded', $e, null, ['version' => $e->version, 'sha256' => $e->sha256,
            'include_counterparty_documents' => $e->include_counterparty_documents]);

        return PrivateStorage::disk()->download($e->path, 'pacote-contador-'.$closing->competence->format('Y-m').'-v'.$e->version.'.zip', [
            'Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{0: ClosingScope, 1: PeriodClosing|null} */
    private function closing(Request $request): array
    {
        $data = $request->validate(['fiscal_entity_id' => ['required', 'string', Rule::when($request->input('fiscal_entity_id') !== 'none', ['uuid'])], 'month' => ['required', 'date_format:Y-m']]);
        $entity = $data['fiscal_entity_id'] === 'none' ? null : (FiscalEntity::query()->whereKey($data['fiscal_entity_id'])->first() ?? throw new NotFoundHttpException);
        $scope = ClosingScope::for($entity, $data['month']);
        $closing = ManageClosing::find($scope);
        if (! $scope->visibleTo($this->context) || ($closing !== null && ! $this->frozenVisible($closing))) {
            throw new NotFoundHttpException;
        }

        return [$scope, $closing];
    }

    private function scopeOf(PeriodClosing $closing): ClosingScope
    {
        $entity = $closing->fiscal_entity_id !== null ? FiscalEntity::query()->whereKey($closing->fiscal_entity_id)->first() : null;

        return ClosingScope::for($entity, $closing->competence->format('Y-m'));
    }

    /**
     * Escopo histórico: quem baixa precisa acessar também as unidades congeladas nas versões do mês
     * (uma unidade que mudou de CNPJ depois continua protegida no pacote antigo).
     */
    private function frozenVisible(PeriodClosing $closing): bool
    {
        $accessible = $this->context->accessibleUnitIds();
        if ($accessible === null) {
            return true;
        }
        foreach (PeriodClosingVersion::query()->where('closing_id', $closing->id)->get(['snapshot']) as $v) {
            $frozen = array_map(fn ($u) => (string) $u['id'], $v->snapshot['scope']['units'] ?? []);
            if (array_diff($frozen, $accessible) !== []) {
                return false;
            }
        }

        return true;
    }

    private function hasDataset(PeriodClosing $closing): bool
    {
        return $closing->current_version_id !== null && PeriodClosingDataset::query()->where('closing_version_id', $closing->current_version_id)->exists();
    }

    /** @return array<string, mixed> */
    private function present(AccountingExport $e, ?PeriodClosing $closing): array
    {
        $ready = $e->status === 'ready' && $e->expires_at->isFuture();
        $superseded = $closing !== null && (! $closing->locked() || $closing->current_version_id !== $e->closing_version_id);

        return [
            'id' => $e->id, 'version' => $e->version, 'status' => $ready || $e->status !== 'ready' ? $e->status : 'expired',
            'status_label' => match ($e->status) {
                'queued' => 'Na fila', 'running' => 'Gerando', 'ready' => $ready ? 'Pronto' : 'Expirado', 'failed' => 'Falhou', default => 'Expirado'
            },
            'size_label' => $e->size_bytes === null ? null : ($e->size_bytes < 1048576 ? max(1, (int) round($e->size_bytes / 1024)).' KB' : number_format($e->size_bytes / 1048576, 1, ',', '.').' MB'), 'sha256' => $e->sha256,
            'superseded' => $superseded, 'include_counterparty_documents' => $e->include_counterparty_documents,
            'files' => $e->manifest !== null ? count($e->manifest['files'] ?? []) : null, 'omitted' => $e->manifest !== null ? count($e->manifest['omitted_documents'] ?? []) : null,
            'error' => $e->error, 'error_label' => $e->error === null ? null : match ($e->error) {
                'closing_changed' => 'O mês foi reaberto ou encerrado de novo durante a geração. Gere o pacote da versão atual.',
                'closing_dataset_missing' => 'Encerramento anterior aos dados congelados: reabra e encerre o mês de novo.',
                'closing_dataset_tampered' => 'Os dados congelados do encerramento não conferem com o SHA-256 gravado. Nada foi gerado.',
                'zip_manifest_mismatch' => 'O arquivo gerado não conferiu com o manifesto. Nada foi liberado; tente de novo.',
                'storage_unavailable' => 'O armazenamento de arquivos está temporariamente indisponível. Tente de novo.',
                default => 'Falha ao gerar. Tente de novo; se repetir, fale com o suporte.',
            }, 'created_label' => $e->created_at->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i'),
            'expires_label' => $e->expires_at->setTimezone('America/Sao_Paulo')->format('d/m/Y'),
            'download_url' => $ready ? URL::temporarySignedRoute('accounting.exports.download', now()->addMinutes(AccountingExport::LINK_MINUTES),
                ['organization' => $e->organization_id, 'export' => $e->id], absolute: false) : null,
        ];
    }
}
