<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Counterparties\SaveCounterparty;
use App\Audit\AuditLogger;
use App\Domain\Access\Permission;
use App\Domain\Counterparties\CounterpartyRole;
use App\Http\Controllers\Controller;
use App\Models\Counterparty;
use App\Support\Fiscal\TaxId;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Contrapartes (1.24a). Documento sempre mascarado; o completo só com fiscal.document.view_full,
 * por pedido explícito (reveal) que fica no histórico sem o valor.
 */
final class CounterpartyController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(Request $request, SaveCounterparty $save): JsonResponse
    {
        $this->authorizePermission(Permission::CounterpartiesView);
        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'role' => ['sometimes', 'nullable', Rule::in(CounterpartyRole::values())],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'all'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $q = trim((string) ($data['q'] ?? ''));
        // Documento: só por igualdade exata no índice cego. Nome: por trecho.
        $byTaxId = $q !== '' && TaxId::detect(TaxId::normalize($q)) !== null ? $save->findByTaxId($q) : null;
        $page = Counterparty::query()
            ->when($byTaxId !== null, fn ($query) => $query->whereKey($byTaxId->id))
            ->when($byTaxId === null && $q !== '', fn ($query) => $query->where(fn ($w) => $w->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('trade_name', 'ilike', '%'.addcslashes($q, '%_\\').'%')))
            ->when(! empty($data['role']), fn ($query) => $query->whereJsonContains('roles', (string) $data['role']))
            ->when(($data['status'] ?? 'active') !== 'all', fn ($query) => $query->where('status', $data['status'] ?? 'active'))
            ->orderByRaw('lower(name)')->paginate(30);

        return response()->json([
            'data' => collect($page->items())->map(fn (Counterparty $c) => $this->row($c))->values(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'roles' => CounterpartyRole::options(),
                'allowed_actions' => $this->context->can(Permission::CounterpartiesManage) ? ['create'] : [],
            ],
        ]);
    }

    public function show(string $counterparty): JsonResponse
    {
        $this->authorizePermission(Permission::CounterpartiesView);

        return response()->json(['data' => $this->detail(Counterparty::query()->with(['client', 'professional'])->findOrFail($counterparty))]);
    }

    public function store(Request $request, SaveCounterparty $save): JsonResponse
    {
        $this->authorizePermission(Permission::CounterpartiesManage);
        $data = $request->validate($this->rules(true), [], $this->names());

        return response()->json(['data' => $this->detail($save->create($data, $request->user()?->getAuthIdentifier()))], 201);
    }

    public function update(Request $request, string $counterparty, SaveCounterparty $save): JsonResponse
    {
        $this->authorizePermission(Permission::CounterpartiesManage);
        $model = Counterparty::query()->findOrFail($counterparty);
        $data = $request->validate($this->rules(false), [], $this->names());

        return response()->json(['data' => $this->detail($save->update($model, $data)->load(['client', 'professional']))]);
    }

    /** Leitura integral do documento: permissão própria e registro no histórico (sem o valor). */
    public function reveal(string $counterparty, AuditLogger $audit): JsonResponse
    {
        $this->authorizePermission(Permission::FiscalDocumentViewFull);
        $model = Counterparty::query()->findOrFail($counterparty);
        if ($model->tax_id_type === null) {
            return response()->json(['data' => ['tax_id' => null]]);
        }
        $audit->record('counterparty.tax_id_revealed', $model, null, ['name' => $model->name, 'document' => TaxId::label($model->tax_id_type)]);

        return response()->json(['data' => ['tax_id' => $model->formattedTaxId(), 'type' => $model->tax_id_type]])
            ->header('Cache-Control', 'no-store, private');
    }

    /** @return array<string, mixed> */
    private function row(Counterparty $c): array
    {
        return [
            'id' => $c->id, 'kind' => $c->kind, 'name' => $c->name, 'trade_name' => $c->trade_name,
            'tax_id_type' => $c->tax_id_type, 'tax_id_masked' => $c->maskedTaxId(),
            'roles' => $c->roles, 'roles_label' => implode(', ', array_map(fn ($r) => CounterpartyRole::from($r)->label(), $c->roles)),
            'city' => $c->city, 'state' => $c->state, 'status' => $c->status,
            'linked' => $c->client_id !== null ? 'client' : ($c->professional_id !== null ? 'professional' : null),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(Counterparty $c): array
    {
        $canManage = $this->context->can(Permission::CounterpartiesManage);
        $contacts = $this->context->can(Permission::ClientsView) || $canManage;

        return $this->row($c) + [
            'municipal_registration' => $c->municipal_registration, 'state_registration' => $c->state_registration,
            'address' => array_combine(Counterparty::ADDRESS, array_map(fn ($k) => $c->{$k}, Counterparty::ADDRESS)),
            'fiscal_address_complete' => $c->hasFiscalAddress(),
            'email' => $contacts ? $c->email : null, 'phone' => $contacts ? $c->phone : null,
            'notes' => $c->notes,
            'client' => $c->client ? ['id' => $c->client->id, 'name' => $c->client->name] : null,
            'professional' => $c->professional ? ['id' => $c->professional->id, 'name' => $c->professional->display_name] : null,
            'allowed_actions' => array_values(array_filter([
                $canManage ? 'edit' : null,
                $c->tax_id_type !== null && $this->context->can(Permission::FiscalDocumentViewFull) ? 'reveal_tax_id' : null,
            ])),
        ];
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'kind' => [$req, Rule::in(['person', 'company'])],
            'name' => [$req, 'string', 'min:2', 'max:120'],
            'trade_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:20'],
            'roles' => ['sometimes', 'array', 'max:11'], 'roles.*' => [Rule::in(CounterpartyRole::values())],
            'municipal_registration' => ['sometimes', 'nullable', 'string', 'max:20'],
            'state_registration' => ['sometimes', 'nullable', 'string', 'max:20'],
            'street' => ['sometimes', 'nullable', 'string', 'max:120'], 'number' => ['sometimes', 'nullable', 'string', 'max:10'],
            'complement' => ['sometimes', 'nullable', 'string', 'max:60'], 'district' => ['sometimes', 'nullable', 'string', 'max:60'],
            'city' => ['sometimes', 'nullable', 'string', 'max:60'], 'state' => ['sometimes', 'nullable', 'string', 'size:2', 'alpha'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'regex:/^\d{5}-?\d{3}$/'],
            'city_ibge' => ['sometimes', 'nullable', 'string', 'regex:/^\d{7}$/'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:120'], 'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:300'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            ...($creating ? ['client_id' => ['sometimes', 'nullable', 'uuid'], 'professional_id' => ['sometimes', 'nullable', 'uuid']] : []),
        ];
    }

    /** @return array<string, string> */
    private function names(): array
    {
        return ['kind' => 'tipo', 'name' => 'nome', 'tax_id' => 'documento', 'city_ibge' => 'código IBGE do município', 'postal_code' => 'CEP', 'state' => 'UF'];
    }
}
