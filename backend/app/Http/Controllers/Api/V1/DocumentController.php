<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Documents\ManageDocuments;
use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Comprovantes e documentos (1.27). Regras em App\Actions\Documents\ManageDocuments. */
final class DocumentController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly ManageDocuments $documents) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::DocumentsView);
        $data = $request->validate([
            'attachable_type' => ['sometimes', 'nullable', Rule::in(Document::ATTACHABLES)], 'attachable_id' => ['sometimes', 'nullable', 'uuid'],
            'month' => ['sometimes', 'nullable', 'date_format:Y-m'], 'kind' => ['sometimes', 'nullable', Rule::in(array_keys(Document::KINDS))],
            'unit_id' => ['sometimes', 'nullable', 'uuid'], 'discarded' => ['sometimes', 'boolean'],
        ]);
        $accessible = $this->context->accessibleUnitIds();
        $docs = Document::query()->with(['uploader', 'unit'])
            ->when(! empty($data['attachable_type']), fn ($q) => $q->where('attachable_type', $data['attachable_type']))
            ->when(! empty($data['attachable_id']), fn ($q) => $q->where('attachable_id', $data['attachable_id']))
            ->when(! empty($data['month']), fn ($q) => $q->whereDate('competence', $data['month'].'-01'))
            ->when(! empty($data['kind']), fn ($q) => $q->where('kind', $data['kind']))
            ->when(! empty($data['unit_id']), fn ($q) => $q->where('unit_id', $data['unit_id']))
            ->when($accessible !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('unit_id')->orWhereIn('unit_id', $accessible ?? [])))
            ->when(! $this->context->can(Permission::ContractsManage), fn ($q) => $q->where(fn ($w) => $w->whereNull('attachable_type')->orWhere('attachable_type', '!=', 'contract')))
            ->when(! $this->context->can(Permission::CounterpartiesView), fn ($q) => $q->where(fn ($w) => $w->whereNull('attachable_type')->orWhere('attachable_type', '!=', 'counterparty')))
            ->when(($data['discarded'] ?? false) === true, fn ($q) => $q->whereNotNull('discarded_at'), fn ($q) => $q->whereNull('discarded_at'))
            ->whereNull('purged_at')->orderByDesc('created_at')->limit(200)->get();

        return response()->json(['data' => $docs->map(fn (Document $d) => $this->present($d))->values(), 'meta' => [
            'kinds' => collect(Document::KINDS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'max_mb' => 10, 'accept' => '.pdf,.jpg,.jpeg,.png,.webp,.xml,.ofx,.csv,.txt,.xlsx',
            'can_upload' => $this->context->can(Permission::DocumentsManage),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::DocumentsManage);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240'],
            'kind' => ['required', Rule::in(array_keys(Document::KINDS))],
            'attachable_type' => ['nullable', Rule::in(Document::ATTACHABLES), 'required_with:attachable_id'],
            'attachable_id' => ['nullable', 'uuid', 'required_with:attachable_type'],
            'unit_id' => ['nullable', 'uuid'], 'competence' => ['nullable', 'date_format:Y-m'], 'title' => ['nullable', 'string', 'max:120'],
        ], [], ['file' => 'arquivo', 'kind' => 'tipo']);
        /** @var array{kind: string, attachable_type?: string|null, attachable_id?: string|null, unit_id?: string|null, competence?: string|null, title?: string|null} $data */
        $doc = $this->documents->upload($request->file('file'), $data);

        return response()->json(['data' => $this->present($doc->load(['uploader', 'unit']))], 201);
    }

    /** Download auditado; nunca exibido inline (sem execução no navegador). */
    public function download(string $document, AuditLogger $audit): StreamedResponse
    {
        $doc = $this->find($document);
        if ($doc->purged_at !== null || ! Storage::disk(Document::DISK)->exists($doc->path)) {
            throw new NotFoundHttpException;
        }
        $audit->record('document.downloaded', $doc, null, ['kind' => $doc->kind], $doc->unit_id);

        return Storage::disk(Document::DISK)->download($doc->path, $doc->downloadName(), [
            'Content-Type' => $doc->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function discard(Request $request, string $document): JsonResponse
    {
        $this->authorizePermission(Permission::DocumentsManage);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [], ['reason' => 'motivo']);
        $doc = $this->documents->discard($this->find($document), $data['reason']);

        return response()->json(['data' => $this->present($doc->load(['uploader', 'unit']))]);
    }

    private function find(string $id): Document
    {
        $doc = Document::query()->whereKey($id)->first();
        if ($doc === null || ! $this->documents->canView($doc)) {
            throw new NotFoundHttpException; // não revela a existência do documento
        }

        return $doc;
    }

    /** @return array<string, mixed> */
    private function present(Document $d): array
    {
        $discarded = $d->discarded_at !== null;

        return [
            'id' => $d->id, 'kind' => $d->kind, 'kind_label' => Document::KINDS[$d->kind], 'title' => $d->title, 'file_name' => $d->downloadName(),
            'extension' => $d->extension, 'size_label' => $d->size_bytes >= 1048576 ? number_format($d->size_bytes / 1048576, 1, ',', '.').' MB' : max(1, (int) round($d->size_bytes / 1024)).' KB',
            'sha256' => $d->sha256, 'attachable_type' => $d->attachable_type, 'attachable_id' => $d->attachable_id, 'unit_id' => $d->unit_id,
            'competence_label' => $d->competence?->format('m/Y'), 'retention_label' => $d->retention_until->format('d/m/Y'),
            'uploaded_by' => $d->uploader !== null ? $d->uploader->name : null, 'created_label' => $d->created_at->setTimezone($d->unit->timezone ?? 'America/Sao_Paulo')->format('d/m/Y H:i'),
            'discarded' => $discarded, 'discard_reason' => $d->discard_reason,
            'download_url' => "/api/v1/organizations/{$d->organization_id}/documents/{$d->id}/download",
            'allowed_actions' => ! $discarded && $this->context->can(Permission::DocumentsManage) ? ['download', 'discard'] : ['download'],
        ];
    }
}
