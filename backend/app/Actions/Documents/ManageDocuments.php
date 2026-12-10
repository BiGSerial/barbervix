<?php

namespace App\Actions\Documents;

use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Documents\FileInspector;
use App\Domain\Documents\SafeTitle;
use App\Exceptions\BusinessRuleException;
use App\Models\Bill;
use App\Models\Counterparty;
use App\Models\Document;
use App\Models\LedgerEntry;
use App\Models\ProfessionalContract;
use App\Models\Receivable;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Comprovantes e documentos (1.27). O arquivo passa pela quarentena (FileInspector) antes de ser
 * gravado; fica em disco privado com nome gerado; hash SHA-256; retenção definida; descarte com motivo.
 */
final class ManageDocuments
{
    /** Retenção padrão: 5 anos contados do fim do ano da competência (a confirmar com o contador). */
    public const RETENTION_YEARS = 5;

    /** Arquivo descartado ainda pode ser recuperado por este prazo antes da remoção definitiva. */
    public const DISCARD_GRACE_DAYS = 30;

    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /**
     * @param  array{kind: string, attachable_type?: string|null, attachable_id?: string|null, unit_id?: string|null, competence?: string|null, title?: string|null}  $data
     */
    public function upload(UploadedFile $file, array $data): Document
    {
        $info = FileInspector::inspect((string) $file->getRealPath(), $file->getClientOriginalExtension());
        $scope = $this->scope($data['attachable_type'] ?? null, $data['attachable_id'] ?? null, $data['unit_id'] ?? null);
        $competence = isset($data['competence'])
            ? CarbonImmutable::parse($data['competence'].'-01')
            : ($scope['competence'] ?? CarbonImmutable::now()->startOfMonth());
        $given = (string) ($data['title'] ?? '');
        $title = SafeTitle::from($given !== '' ? $given : $file->getClientOriginalName(), Document::KINDS[$data['kind']]);
        $sha = (string) hash_file('sha256', (string) $file->getRealPath());
        $orgId = $this->context->organizationId();
        $path = "documents/{$orgId}/".$competence->format('Y').'/'.Str::uuid7().'.'.$info['extension'];
        Storage::disk(Document::DISK)->putFileAs(dirname($path), $file, basename($path));

        try {
            return DB::transaction(function () use ($data, $scope, $competence, $title, $sha, $path, $info, $file) {
                $doc = new Document([
                    'unit_id' => $scope['unit_id'], 'fiscal_entity_id' => $scope['fiscal_entity_id'], 'kind' => $data['kind'],
                    'attachable_type' => $data['attachable_type'] ?? null, 'attachable_id' => $data['attachable_id'] ?? null,
                    'competence' => $competence->toDateString(), 'title' => $title, 'extension' => $info['extension'], 'mime' => $info['mime'],
                    'size_bytes' => (int) $file->getSize(), 'sha256' => $sha, 'path' => $path,
                    'retention_until' => $competence->endOfYear()->addYears(self::RETENTION_YEARS)->toDateString(),
                    'uploaded_by' => auth()->id(),
                ]);
                $doc->save();
                // auditoria sem título (pode ter nome de pessoa) e sem conteúdo
                $this->audit->record('document.uploaded', $doc, null, ['kind' => $doc->kind, 'attachable_type' => $doc->attachable_type, 'size_bytes' => $doc->size_bytes, 'sha256' => $sha], $doc->unit_id);

                return $doc;
            });
        } catch (UniqueConstraintViolationException) {
            Storage::disk(Document::DISK)->delete($path);
            throw new BusinessRuleException('document_duplicate', 'Este mesmo arquivo já está anexado a este registro.', 409);
        } catch (\Throwable $e) {
            Storage::disk(Document::DISK)->delete($path);
            throw $e;
        }
    }

    public function discard(Document $doc, string $reason): Document
    {
        if ($doc->discarded_at !== null) {
            throw new BusinessRuleException('document_discarded', 'Este documento já foi descartado.', 409);
        }

        return DB::transaction(function () use ($doc, $reason) {
            $doc->forceFill([
                'discarded_at' => now(), 'discarded_by' => auth()->id(), 'discard_reason' => $reason,
                'retention_until' => CarbonImmutable::now()->addDays(self::DISCARD_GRACE_DAYS)->toDateString(),
            ])->save();
            $this->audit->record('document.discarded', $doc, null, ['reason' => $reason], $doc->unit_id);

            return $doc;
        });
    }

    /** Remove do disco os arquivos com retenção vencida (descartados após a carência). Idempotente. */
    public function purge(): int
    {
        $count = 0;
        Document::query()->whereNull('purged_at')->whereDate('retention_until', '<', CarbonImmutable::now()->toDateString())
            ->each(function (Document $doc) use (&$count) {
                Storage::disk(Document::DISK)->delete($doc->path);
                DB::transaction(function () use ($doc) {
                    $doc->forceFill(['purged_at' => now()])->save();
                    $this->audit->record('document.purged', $doc, null, ['kind' => $doc->kind, 'discarded' => $doc->discarded_at !== null], $doc->unit_id);
                });
                $count++;
            });

        return $count;
    }

    /** Quem pode ver este documento (além de documents.view): unidade acessível e permissão do registro. */
    public function canView(Document $doc): bool
    {
        if (! $this->context->can(Permission::DocumentsView)) {
            return false;
        }
        if ($doc->unit_id !== null && $this->context->accessibleUnit($doc->unit_id) === null) {
            return false;
        }

        return match ($doc->attachable_type) {
            'contract' => $this->context->can(Permission::ContractsManage),
            'counterparty' => $this->context->can(Permission::CounterpartiesView),
            default => true,
        };
    }

    /**
     * Resolve o registro ao qual o documento se vincula, checando organização, unidade e permissão.
     *
     * @return array{unit_id: string|null, fiscal_entity_id: string|null, competence: CarbonImmutable|null}
     */
    private function scope(?string $type, ?string $id, ?string $unitId): array
    {
        if ($type === null || $id === null) {
            $unit = $unitId !== null ? ($this->context->accessibleUnit($unitId) ?? throw new NotFoundHttpException) : null;

            return ['unit_id' => $unit?->id, 'fiscal_entity_id' => $unit instanceof Unit ? $unit->fiscal_entity_id : null, 'competence' => null];
        }
        /** @var Model|null $record */
        $record = match ($type) {
            'bill' => Bill::query()->whereKey($id)->first(),
            'receivable' => Receivable::query()->whereKey($id)->first(),
            'ledger_entry' => LedgerEntry::query()->whereKey($id)->first(),
            'counterparty' => $this->context->can(Permission::CounterpartiesView) ? Counterparty::query()->whereKey($id)->first() : null,
            'contract' => $this->context->can(Permission::ContractsManage) ? ProfessionalContract::query()->whereKey($id)->first() : null,
            default => null,
        };
        if ($record === null) {
            throw new NotFoundHttpException;
        }
        $attrs = $record->getAttributes(); // nem todo registro tem unidade/competência (modo estrito)
        $recordUnit = is_string($attrs['unit_id'] ?? null) ? $attrs['unit_id'] : null;
        $unit = $recordUnit !== null ? $this->context->accessibleUnit($recordUnit) : null;
        if ($recordUnit !== null && $unit === null) {
            throw new NotFoundHttpException;
        }
        $fiscal = is_string($attrs['fiscal_entity_id'] ?? null) ? $attrs['fiscal_entity_id'] : $unit?->fiscal_entity_id;
        $competence = isset($attrs['competence']) && is_string($attrs['competence']) ? CarbonImmutable::parse($attrs['competence'])->startOfMonth() : null;

        return ['unit_id' => $recordUnit, 'fiscal_entity_id' => $fiscal, 'competence' => $competence];
    }
}
