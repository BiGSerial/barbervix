<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Fiscal\SaveFiscalEntity;
use App\Domain\Access\Permission;
use App\Http\Controllers\Controller;
use App\Models\FiscalEntity;
use App\Models\Unit;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Empresas (CNPJ) do estabelecimento (1.24a). */
final class FiscalEntityController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    public function index(): JsonResponse
    {
        if (! $this->context->can(Permission::FiscalManage) && ! $this->context->can(Permission::FinanceView)) {
            throw new AuthorizationException;
        }
        $entities = FiscalEntity::query()->with('units')->orderBy('legal_name')->get();

        return response()->json([
            'data' => $entities->map(fn (FiscalEntity $e) => $this->row($e))->values(),
            'meta' => [
                'regimes' => collect(FiscalEntity::REGIMES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
                'units' => Unit::query()->orderBy('name')->get(['id', 'name', 'fiscal_entity_id']),
                'allowed_actions' => $this->context->can(Permission::FiscalManage) ? ['create'] : [],
            ],
        ]);
    }

    public function store(Request $request, SaveFiscalEntity $save): JsonResponse
    {
        $this->authorizePermission(Permission::FiscalManage);

        return response()->json(['data' => $this->row($save->save(null, $request->validate($this->rules(true)))->load('units'))], 201);
    }

    public function update(Request $request, string $entity, SaveFiscalEntity $save): JsonResponse
    {
        $this->authorizePermission(Permission::FiscalManage);
        $model = FiscalEntity::query()->findOrFail($entity);

        return response()->json(['data' => $this->row($save->save($model, $request->validate($this->rules(false)))->load('units'))]);
    }

    /** @return array<string, mixed> */
    private function row(FiscalEntity $e): array
    {
        return [
            'id' => $e->id, 'legal_name' => $e->legal_name, 'trade_name' => $e->trade_name, 'cnpj' => $e->cnpj, 'cnpj_label' => $e->formattedCnpj(),
            'tax_regime' => $e->tax_regime, 'tax_regime_label' => FiscalEntity::REGIMES[$e->tax_regime] ?? $e->tax_regime,
            'municipal_registration' => $e->municipal_registration, 'state_registration' => $e->state_registration,
            'address' => $e->only(['street', 'number', 'complement', 'district', 'city', 'state', 'postal_code', 'city_ibge']),
            'status' => $e->status, 'label' => $e->label(),
            'units' => $e->units->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(),
            'allowed_actions' => $this->context->can(Permission::FiscalManage) ? ['edit'] : [],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'legal_name' => [$req, 'string', 'min:2', 'max:120'], 'trade_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'cnpj' => [$req, 'string', 'max:20'], 'tax_regime' => ['sometimes', Rule::in(array_keys(FiscalEntity::REGIMES))],
            'municipal_registration' => ['sometimes', 'nullable', 'string', 'max:20'], 'state_registration' => ['sometimes', 'nullable', 'string', 'max:20'],
            'street' => ['sometimes', 'nullable', 'string', 'max:120'], 'number' => ['sometimes', 'nullable', 'string', 'max:10'],
            'complement' => ['sometimes', 'nullable', 'string', 'max:60'], 'district' => ['sometimes', 'nullable', 'string', 'max:60'],
            'city' => ['sometimes', 'nullable', 'string', 'max:60'], 'state' => ['sometimes', 'nullable', 'string', 'size:2', 'alpha'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'regex:/^\d{5}-?\d{3}$/'], 'city_ibge' => ['sometimes', 'nullable', 'string', 'regex:/^\d{7}$/'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'unit_ids' => ['sometimes', 'array', 'max:100'], 'unit_ids.*' => ['uuid'],
        ];
    }
}
