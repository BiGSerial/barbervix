<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Finance\ManageFinanceSetup;
use App\Actions\Finance\ManageLedger;
use App\Domain\Access\Permission;
use App\Domain\Finance\FinanceAccess;
use App\Domain\Ledger\ChartOfAccounts;
use App\Domain\Ledger\FinancialAccounts;
use App\Domain\Ledger\LedgerNature;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\ChartAccount;
use App\Models\CostCenter;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\PaymentMethod;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Registro financeiro (1.24b, ADR-0010): extrato de lançamentos, lançamentos manuais, transferências,
 * plano de contas gerencial, centros de custo e contas financeiras. Regras em App\Actions\Finance.
 */
final class LedgerController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly FinanceAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['sometimes', 'nullable', 'uuid'],
            'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'basis' => ['sometimes', Rule::in(['competence', 'cash'])],
            'nature' => ['sometimes', 'nullable', Rule::in(array_map(fn (LedgerNature $n) => $n->value, LedgerNature::cases()))],
            'financial_account_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $units = $this->units($data['unit_id'] ?? null);
        $unitIds = array_values(array_map('strval', $units->modelKeys()));
        $today = CarbonImmutable::now()->setTimezone($units->first()->timezone);
        $from = $data['from'] ?? $today->startOfMonth()->toDateString();
        $to = $data['to'] ?? $today->toDateString();
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 400) {
            throw new BusinessRuleException('period_too_long', 'Escolha um período de até 400 dias.', 422, ['to' => ['Período longo demais.']]);
        }
        $basis = $data['basis'] ?? 'competence';
        $query = LedgerEntry::query()->whereIn('unit_id', $unitIds)
            ->when($basis === 'cash', fn ($q) => $q->where('cash_cents', '!=', 0)->whereBetween('settled_on', [$from, $to]))
            ->when($basis === 'competence', fn ($q) => $q->whereBetween('occurred_on', [$from, $to]))
            ->when(! empty($data['nature']), fn ($q) => $q->where('nature', $data['nature']))
            ->when(! empty($data['financial_account_id']), fn ($q) => $q->where('financial_account_id', $data['financial_account_id']));
        $totals = (array) (clone $query)->toBase()->selectRaw('coalesce(sum(result_cents),0) as result, coalesce(sum(cash_cents),0) as cash, count(*) as n')->first();
        $rows = (clone $query)->with(['unit', 'chartAccount', 'financialAccount', 'counterparty'])
            ->orderByDesc($basis === 'cash' ? 'settled_on' : 'occurred_on')->orderByDesc('created_at')->limit(500)->get();
        $reversed = LedgerEntry::query()->whereIn('reversal_of', $rows->modelKeys())->pluck('reversal_of')->flip();
        $manage = $this->context->can(Permission::LedgerManage);

        return response()->json([
            'data' => $rows->map(fn (LedgerEntry $e) => [
                'id' => $e->id, 'unit' => ['id' => $e->unit_id, 'name' => $e->unit->name],
                'nature' => $e->nature, 'nature_label' => LedgerNature::from($e->nature)->label(),
                'chart_account' => ['id' => $e->chart_account_id, 'code' => $e->chartAccount->code, 'name' => $e->chartAccount->name],
                'financial_account' => $e->financialAccount?->name, 'counterparty' => $e->counterparty?->name,
                'description' => $e->description,
                'occurred_label' => $e->occurred_on->format('d/m/Y'), 'competence_label' => $e->competence?->format('m/Y'), 'settled_label' => $e->settled_on?->format('d/m/Y'),
                'result_cents' => $e->result_cents, 'result_label' => $e->result_cents !== 0 ? Money::format($e->result_cents) : null,
                'cash_cents' => $e->cash_cents, 'cash_label' => $e->cash_cents !== 0 ? Money::format($e->cash_cents) : null,
                'origin_type' => $e->origin_type, 'is_reversal' => $e->reversal_of !== null, 'reversed' => isset($reversed[$e->id]),
                'allowed_actions' => $manage && in_array($e->origin_type, ['manual', 'transfer'], true) && $e->reversal_of === null && ! isset($reversed[$e->id])
                    && $this->access->canManage($e->unit) ? ['reverse'] : [],
            ])->values(),
            'meta' => [
                'from' => $from, 'to' => $to, 'basis' => $basis, 'truncated' => (int) ($totals['n'] ?? 0) > 500,
                'totals' => ['result_label' => Money::format((int) ($totals['result'] ?? 0)), 'cash_label' => Money::format((int) ($totals['cash'] ?? 0)), 'count' => (int) ($totals['n'] ?? 0)],
                'natures' => array_map(fn (LedgerNature $n) => ['key' => $n->value, 'label' => $n->label()], LedgerNature::cases()),
                'manual_natures' => LedgerNature::manualOptions(),
                'can_manage' => $manage,
            ],
        ]);
    }

    public function store(Request $request, ManageLedger $ledger): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'nature' => ['required', Rule::in(array_column(LedgerNature::manualOptions(), 'key'))],
            'amount_cents' => ['required', 'integer', 'between:1,10000000000'],
            'occurred_on' => ['required', 'date_format:Y-m-d'], 'competence' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'settled_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'direction' => ['sometimes', 'nullable', Rule::in(['in', 'out'])], 'effect' => ['sometimes', 'nullable', Rule::in(['cash', 'result'])],
            'description' => ['required', 'string', 'min:3', 'max:120'],
            'financial_account_id' => ['sometimes', 'nullable', 'uuid', $this->owned('financial_accounts')->where('active', true)],
            'counterparty_id' => ['sometimes', 'nullable', 'uuid', $this->owned('counterparties')],
            'cost_center_id' => ['sometimes', 'nullable', 'uuid', $this->owned('cost_centers')],
            'chart_account_id' => ['sometimes', 'nullable', 'uuid', $this->owned('chart_accounts')],
        ], [], ['amount_cents' => 'valor', 'occurred_on' => 'data', 'description' => 'descrição', 'nature' => 'natureza']);
        $unit = $this->manageable((string) $data['unit_id']);
        $entries = $ledger->manual($unit, $data, $this->user($request));

        return response()->json(['data' => ['ids' => array_map(fn (LedgerEntry $e) => $e->id, $entries)]], 201);
    }

    public function transfer(Request $request, ManageLedger $ledger): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'from_account_id' => ['required', 'uuid', $this->owned('financial_accounts')->where('active', true)],
            'to_account_id' => ['required', 'uuid', $this->owned('financial_accounts')->where('active', true)],
            'amount_cents' => ['required', 'integer', 'between:1,10000000000'], 'occurred_on' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'min:3', 'max:100'],
        ], [], ['from_account_id' => 'conta de origem', 'to_account_id' => 'conta de destino', 'amount_cents' => 'valor', 'occurred_on' => 'data']);
        $unit = $this->manageable((string) $data['unit_id']);
        $entries = $ledger->transfer($unit, FinancialAccount::query()->whereKey($data['from_account_id'])->firstOrFail(), FinancialAccount::query()->whereKey($data['to_account_id'])->firstOrFail(),
            (int) $data['amount_cents'], (string) $data['occurred_on'], (string) $data['description'], $this->user($request));

        return response()->json(['data' => ['ids' => array_map(fn (LedgerEntry $e) => $e->id, $entries)]], 201);
    }

    public function reverse(Request $request, string $entry, ManageLedger $ledger): JsonResponse
    {
        $model = LedgerEntry::query()->with('unit')->find($entry) ?? throw new NotFoundHttpException;
        $this->manageable($model->unit_id);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [], ['reason' => 'motivo'])['reason'];

        return response()->json(['data' => ['ids' => array_map(fn (LedgerEntry $e) => $e->id, $ledger->reverse($model, $reason))]]);
    }

    // ───────────── Cadastros ─────────────

    public function setup(): JsonResponse
    {
        $this->authorizeView();
        $units = $this->units(null);
        foreach ($units as $unit) {
            if ($this->context->can(Permission::LedgerManage)) {
                FinancialAccounts::drawer($unit); // garante a gaveta de cada unidade
            }
        }
        ChartOfAccounts::seedDefaults();
        $unitIds = $units->modelKeys();

        return response()->json(['data' => [
            'chart_accounts' => ChartAccount::query()->orderByRaw("string_to_array(code, '.')::int[]")->get()->map(fn (ChartAccount $a) => [
                'id' => $a->id, 'parent_id' => $a->parent_id, 'key' => $a->key, 'code' => $a->code, 'name' => $a->name, 'nature' => $a->nature,
                'nature_label' => ChartOfAccounts::NATURES[$a->nature] ?? $a->nature, 'system' => $a->system, 'active' => $a->active,
            ])->values(),
            'cost_centers' => CostCenter::query()->orderBy('code')->get(['id', 'unit_id', 'code', 'name', 'active']),
            'financial_accounts' => FinancialAccount::query()->where(fn ($q) => $q->whereNull('unit_id')->orWhereIn('unit_id', $unitIds))->orderBy('kind')->orderBy('name')->get()
                ->map(fn (FinancialAccount $a) => [
                    'id' => $a->id, 'unit_id' => $a->unit_id, 'kind' => $a->kind, 'kind_label' => FinancialAccount::KINDS[$a->kind] ?? $a->kind, 'name' => $a->name,
                    'institution' => $a->institution, 'account_hint' => $a->account_hint, 'opening_balance_cents' => $a->opening_balance_cents,
                    'opening_on' => $a->opening_on?->toDateString(), 'active' => $a->active,
                ])->values(),
            'payment_methods' => PaymentMethod::query()->whereIn('unit_id', $unitIds)->where('active', true)->orderBy('position')->get(['id', 'unit_id', 'name', 'kind', 'financial_account_id']),
            'kinds' => collect(FinancialAccount::KINDS)->except('cash_drawer')->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'can_manage' => $this->context->can(Permission::LedgerManage),
        ]]);
    }

    public function storeChartAccount(Request $request, ManageFinanceSetup $setup): JsonResponse
    {
        $this->authorizeLedger();
        $data = $request->validate(['parent_id' => ['required', 'uuid', $this->owned('chart_accounts')->whereNull('parent_id')], 'name' => ['required', 'string', 'min:2', 'max:80']]);

        return response()->json(['data' => $setup->createChartAccount(ChartAccount::query()->whereKey($data['parent_id'])->firstOrFail(), (string) $data['name'])], 201);
    }

    public function updateChartAccount(Request $request, string $account, ManageFinanceSetup $setup): JsonResponse
    {
        $this->authorizeLedger();
        $data = $request->validate(['name' => ['sometimes', 'string', 'min:2', 'max:80'], 'active' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $setup->updateChartAccount(ChartAccount::query()->find($account) ?? throw new NotFoundHttpException, $data)]);
    }

    public function saveCostCenter(Request $request, ManageFinanceSetup $setup, ?string $center = null): JsonResponse
    {
        $this->authorizeLedger();
        $req = $center === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'code' => [$req, 'string', 'min:1', 'max:12', 'regex:/^[A-Za-z0-9.\-]+$/'], 'name' => [$req, 'string', 'min:2', 'max:60'],
            'unit_id' => ['sometimes', 'nullable', 'uuid'], 'active' => ['sometimes', 'boolean'],
        ], [], ['code' => 'código', 'name' => 'nome']);
        $this->assertUnit($data['unit_id'] ?? null);
        $model = $center === null ? null : (CostCenter::query()->find($center) ?? throw new NotFoundHttpException);

        return response()->json(['data' => $setup->saveCostCenter($model, $data)], $center === null ? 201 : 200);
    }

    public function saveFinancialAccount(Request $request, ManageFinanceSetup $setup, ?string $account = null): JsonResponse
    {
        $this->authorizeLedger();
        $req = $account === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'kind' => [$req, Rule::in(array_keys(FinancialAccount::KINDS))], 'name' => [$req, 'string', 'min:2', 'max:60'],
            'institution' => ['sometimes', 'nullable', 'string', 'max:60'], 'account_hint' => ['sometimes', 'nullable', 'string', 'max:6'],
            'unit_id' => ['sometimes', 'nullable', 'uuid'],
            'fiscal_entity_id' => ['sometimes', 'nullable', 'uuid', $this->owned('fiscal_entities')],
            'opening_balance_cents' => ['sometimes', 'integer', 'between:-10000000000,10000000000'], 'opening_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'active' => ['sometimes', 'boolean'],
        ], [], ['kind' => 'tipo', 'name' => 'nome', 'account_hint' => 'final da conta']);
        $this->assertUnit($data['unit_id'] ?? null);
        $model = $account === null ? null : (FinancialAccount::query()->find($account) ?? throw new NotFoundHttpException);

        return response()->json(['data' => $setup->saveFinancialAccount($model, $data, $this->user($request)->id)], $account === null ? 201 : 200);
    }

    public function mapPaymentMethod(Request $request, string $method, ManageFinanceSetup $setup): JsonResponse
    {
        $this->authorizeLedger();
        $model = PaymentMethod::query()->find($method) ?? throw new NotFoundHttpException;
        if ($this->context->accessibleUnit($model->unit_id) === null) {
            throw new NotFoundHttpException;
        }
        $data = $request->validate(['financial_account_id' => ['present', 'nullable', 'uuid', $this->owned('financial_accounts')->where('active', true)]]);
        $account = $data['financial_account_id'] === null ? null : FinancialAccount::query()->whereKey($data['financial_account_id'])->firstOrFail();
        $saved = $setup->mapPaymentMethod($model, $account);

        return response()->json(['data' => ['id' => $saved->id, 'financial_account_id' => $saved->financial_account_id]]);
    }

    // ───────────── apoio ─────────────

    private function owned(string $table): Exists
    {
        return Rule::exists($table, 'id')->where('organization_id', $this->context->organizationId());
    }

    /** @return Collection<int, Unit> */
    private function units(?string $unitId): Collection
    {
        $units = Unit::query()->when($unitId !== null, fn ($q) => $q->whereKey($unitId))->orderBy('name')->get()
            ->filter(fn (Unit $u) => $this->access->canView($u))->values();
        if ($units->isEmpty()) {
            throw $unitId !== null ? new NotFoundHttpException : new AuthorizationException;
        }

        return $units;
    }

    private function manageable(string $unitId): Unit
    {
        $unit = $this->context->accessibleUnit($unitId);
        if ($unit === null) {
            throw new NotFoundHttpException;
        }
        if (! $this->access->canManage($unit) || ! $this->context->can(Permission::LedgerManage)) {
            throw new AuthorizationException;
        }

        return $unit;
    }

    private function assertUnit(?string $unitId): void
    {
        if ($unitId !== null && $this->context->accessibleUnit($unitId) === null) {
            throw new BusinessRuleException('invalid_unit', 'Unidade inválida.', 422, ['unit_id' => ['Unidade inválida.']]);
        }
    }

    private function authorizeView(): void
    {
        if (! $this->context->can(Permission::FinanceView)) {
            throw new AuthorizationException;
        }
    }

    private function authorizeLedger(): void
    {
        if (! $this->context->can(Permission::LedgerManage)) {
            throw new AuthorizationException;
        }
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
