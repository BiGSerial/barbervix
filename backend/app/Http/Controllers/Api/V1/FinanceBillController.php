<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Finance\ManageBills;
use App\Domain\Finance\FinanceAccess;
use App\Domain\Finance\FinanceCategory;
use App\Domain\Finance\RecurringGenerator;
use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\ProfessionalAdjustment;
use App\Models\ProfessionalConsumption;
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

/** Contas a pagar (financeiro 1.23). Regras em App\Actions\Finance\ManageBills. */
class FinanceBillController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly FinanceAccess $access) {}

    public function index(Request $request, RecurringGenerator $generator): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['sometimes', 'nullable', 'uuid'],
            'view' => ['sometimes', Rule::in(['open', 'overdue', 'paid', 'cancelled', 'all'])],
            'month' => ['sometimes', 'nullable', 'date_format:Y-m'],
        ]);
        $units = $this->units($data['unit_id'] ?? null);
        $unitIds = array_values(array_map('strval', $units->modelKeys()));
        $generator->generate($unitIds); // F10: a tela financeira também gera as contas do mês
        $tz = $units->first()->timezone;
        $today = CarbonImmutable::now()->setTimezone($tz)->toDateString();
        $view = $data['view'] ?? 'open';
        $month = empty($data['month']) ? null : ManageBills::month((string) $data['month']);

        $rows = Bill::query()->with(['unit', 'membership.user'])->whereIn('unit_id', $unitIds)
            ->when($view === 'open', fn ($q) => $q->where('status', Bill::OPEN))
            ->when($view === 'overdue', fn ($q) => $q->where('status', Bill::OPEN)->where('due_on', '<', $today))
            ->when(in_array($view, ['paid', 'cancelled'], true), fn ($q) => $q->where('status', $view))
            ->when($month !== null, fn ($q) => $q->where('competence', $month))
            ->orderBy($view === 'paid' ? 'paid_on' : 'due_on', $view === 'paid' ? 'desc' : 'asc')->orderBy('description')->limit(500)->get();

        $open = Bill::query()->whereIn('unit_id', $unitIds)->where('status', Bill::OPEN);
        $in7 = CarbonImmutable::parse($today)->addDays(7)->toDateString();
        $monthStart = CarbonImmutable::parse($today)->startOfMonth()->toDateString();

        return response()->json([
            'data' => $rows->map(fn (Bill $b) => $this->row($b, $today))->values(),
            'meta' => [
                'summary' => [
                    'overdue' => $this->sum((clone $open)->where('due_on', '<', $today)),
                    'next_7_days' => $this->sum((clone $open)->whereBetween('due_on', [$today, $in7])),
                    'open' => $this->sum(clone $open),
                    'paid_this_month' => Money::format((int) Bill::query()->whereIn('unit_id', $unitIds)->where('status', Bill::PAID)->where('paid_on', '>=', $monthStart)->sum('paid_cents')),
                ],
                'categories' => FinanceCategory::options('out'),
                'methods' => collect(Bill::METHODS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
                'units' => $units->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name, 'can_manage' => $this->access->canManage($u)])->values(),
                'today' => $today,
                'max_paid_days_back' => ManageBills::MAX_PAID_DAYS_BACK,
            ],
        ]);
    }

    public function show(string $bill): JsonResponse
    {
        $model = $this->find($bill);
        $today = CarbonImmutable::now()->setTimezone($model->unit->timezone)->toDateString();
        [$adjustments, $consumptions] = $model->status === Bill::OPEN ? ManageBills::candidates($model) : [collect(), collect()];
        $settled = $model->status === Bill::PAID ? [$model->adjustments()->get(), $model->consumptions()->get()] : [collect(), collect()];

        return response()->json(['data' => $this->row($model, $today) + [
            // F16: o que pode ser descontado do salário (em aberto) ou o que foi descontado (paga)
            'deductions' => [
                'available' => $model->status === Bill::OPEN && ManageBills::professionalOf($model) !== null,
                'adjustments' => ($model->status === Bill::PAID ? $settled[0] : $adjustments)->map(fn (ProfessionalAdjustment $a) => [
                    'id' => $a->id, 'label' => 'Vale · '.$a->description, 'date_label' => $a->occurred_on->format('d/m'), 'amount_cents' => $a->amount_cents, 'amount_label' => Money::format($a->amount_cents),
                ])->values(),
                'consumptions' => ($model->status === Bill::PAID ? $settled[1] : $consumptions)->map(fn (ProfessionalConsumption $c) => [
                    'id' => $c->id, 'label' => 'Consumo · '.($c->quantity > 1 ? $c->quantity.'× ' : '').$c->product_name, 'date_label' => CarbonImmutable::parse($c->business_date)->format('d/m'),
                    'amount_cents' => $c->total_cents, 'amount_label' => Money::format($c->total_cents),
                ])->values(),
            ],
        ]]);
    }

    public function store(Request $request, ManageBills $manage): JsonResponse
    {
        $data = $request->validate($this->rules(true), [], $this->names());
        $unit = $this->unit((string) $data['unit_id']);
        $this->authorizeManage($unit);
        $bill = $manage->create($unit, $data, $this->user($request));

        return response()->json(['data' => $this->row($bill->load(['unit', 'membership.user']), $this->today($unit))], 201);
    }

    public function update(Request $request, string $bill, ManageBills $manage): JsonResponse
    {
        $model = $this->find($bill);
        $this->authorizeManage($model->unit);
        $data = $request->validate($this->rules(false), [], $this->names());
        $model = $manage->update($model, $data);

        return response()->json(['data' => $this->row($model->load(['unit', 'membership.user']), $this->today($model->unit))]);
    }

    public function pay(Request $request, string $bill, ManageBills $manage): JsonResponse
    {
        $model = $this->find($bill);
        $this->authorizeManage($model->unit);
        $data = $request->validate([
            'paid_on' => ['required', 'date_format:Y-m-d'], 'method' => ['required', Rule::in(array_keys(Bill::METHODS))],
            'paid_cents' => ['sometimes', 'nullable', 'integer', 'between:0,100000000'], 'note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'adjustment_ids' => ['sometimes', 'array', 'max:200'], 'adjustment_ids.*' => ['uuid'],
            'consumption_ids' => ['sometimes', 'array', 'max:200'], 'consumption_ids.*' => ['uuid'],
            'financial_account_id' => ['sometimes', 'nullable', 'uuid', $this->owned('financial_accounts')],
        ], [], ['paid_on' => 'data do pagamento', 'method' => 'forma', 'paid_cents' => 'valor pago', 'note' => 'observação']);
        $model = $manage->pay($model, [
            'paid_on' => (string) $data['paid_on'], 'method' => (string) $data['method'],
            'paid_cents' => isset($data['paid_cents']) ? (int) $data['paid_cents'] : null, 'note' => $data['note'] ?? null,
            'adjustment_ids' => array_values(array_map('strval', $data['adjustment_ids'] ?? [])), 'consumption_ids' => array_values(array_map('strval', $data['consumption_ids'] ?? [])),
            'financial_account_id' => isset($data['financial_account_id']) ? (string) $data['financial_account_id'] : null,
        ], $this->user($request));

        return response()->json(['data' => $this->row($model->load(['unit', 'membership.user']), $this->today($model->unit))]);
    }

    public function unpay(Request $request, string $bill, ManageBills $manage): JsonResponse
    {
        $model = $this->find($bill);
        $this->authorizeManage($model->unit);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [], ['reason' => 'motivo'])['reason'];

        return response()->json(['data' => $this->row($manage->unpay($model, $reason)->load(['unit', 'membership.user']), $this->today($model->unit))]);
    }

    public function cancel(Request $request, string $bill, ManageBills $manage): JsonResponse
    {
        $model = $this->find($bill);
        $this->authorizeManage($model->unit);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [], ['reason' => 'motivo'])['reason'];

        return response()->json(['data' => $this->row($manage->cancel($model, $reason, $this->user($request))->load(['unit', 'membership.user']), $this->today($model->unit))]);
    }

    /** @return array<string, mixed> */
    private function row(Bill $b, string $today): array
    {
        $overdue = $b->status === Bill::OPEN && $b->due_on->toDateString() < $today;
        $canManage = $this->access->canManage($b->unit);
        $category = FinanceCategory::from($b->category);

        return [
            'id' => $b->id,
            'unit' => ['id' => $b->unit->id, 'name' => $b->unit->name],
            'category' => $b->category, 'category_label' => $category->label(), 'in_dre' => $category->group() !== null,
            'description' => $b->description,
            'person' => $b->membership?->user?->name,
            'amount_cents' => $b->amount_cents, 'amount_label' => Money::format($b->amount_cents),
            'competence' => $b->competence->format('Y-m'), 'competence_label' => $b->competence->format('m/Y'),
            'due_on' => $b->due_on->toDateString(), 'due_label' => $b->due_on->format('d/m/Y'),
            'note' => $b->note,
            'classification' => [
                'chart_account_id' => $b->chart_account_id, 'cost_center_id' => $b->cost_center_id,
                'counterparty_id' => $b->counterparty_id, 'financial_account_id' => $b->financial_account_id,
            ],
            'recurring' => $b->recurring_id !== null,
            'status' => $b->status, 'overdue' => $overdue,
            'status_label' => match (true) {
                $overdue => 'Vencida', $b->status === Bill::PAID => 'Paga', $b->status === Bill::CANCELLED => 'Cancelada', default => 'Em aberto'
            },
            'paid' => $b->status === Bill::PAID ? [
                'on_label' => $b->paid_on?->format('d/m/Y'), 'method' => Bill::METHODS[(string) $b->paid_method],
                'amount_label' => Money::format((int) $b->paid_cents),
                'deductions_label' => $b->deductions_cents > 0 ? Money::format($b->deductions_cents) : null,
                'difference_label' => (int) $b->paid_cents + $b->deductions_cents !== $b->amount_cents ? Money::format((int) $b->paid_cents + $b->deductions_cents - $b->amount_cents) : null,
                'from_cash' => $b->paid_method === 'cash_drawer', 'note' => $b->paid_note,
            ] : null,
            'cancel_reason' => $b->cancel_reason,
            'salary' => $b->membership_id !== null,
            'allowed_actions' => ! $canManage ? [] : match ($b->status) {
                Bill::OPEN => ['edit', 'pay', 'cancel'],
                Bill::PAID => ['unpay'],
                default => [],
            },
        ];
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            ...($creating ? ['unit_id' => ['required', 'uuid']] : []),
            'category' => [$req, Rule::in(array_map(fn (FinanceCategory $c) => $c->value, FinanceCategory::of('out')))],
            'description' => [$req, 'string', 'min:2', 'max:80'],
            'amount_cents' => [$req, 'integer', 'between:1,100000000'],
            'competence' => [$req, 'date_format:Y-m'],
            'due_on' => [$req, 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
            // 1.24b: classificação opcional, sempre conferida na organização
            'chart_account_id' => ['sometimes', 'nullable', 'uuid', $this->owned('chart_accounts')->whereIn('nature', ['expense', 'cost'])->where('active', true)],
            'cost_center_id' => ['sometimes', 'nullable', 'uuid', $this->owned('cost_centers')],
            'counterparty_id' => ['sometimes', 'nullable', 'uuid', $this->owned('counterparties')],
            'financial_account_id' => ['sometimes', 'nullable', 'uuid', $this->owned('financial_accounts')],
        ];
    }

    private function owned(string $table): Exists
    {
        return Rule::exists($table, 'id')->where('organization_id', $this->context->organizationId());
    }

    /** @return array<string, string> */
    private function names(): array
    {
        return ['category' => 'categoria', 'description' => 'descrição', 'amount_cents' => 'valor', 'competence' => 'competência', 'due_on' => 'vencimento', 'note' => 'observação'];
    }

    /** @return array{count: int, label: string} */
    private function sum(mixed $query): array
    {
        return ['count' => (int) $query->count(), 'label' => Money::format((int) $query->sum('amount_cents'))];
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

    private function find(string $id): Bill
    {
        $bill = Bill::query()->with(['unit', 'membership.user'])->whereKey($id)->first();
        if ($bill === null || ! $this->access->canView($bill->unit)) {
            throw new NotFoundHttpException;
        }

        return $bill;
    }

    private function unit(string $id): Unit
    {
        $unit = Unit::query()->whereKey($id)->first();
        if ($unit === null || ! $this->context->canAccessUnit($unit)) {
            throw new NotFoundHttpException;
        }

        return $unit;
    }

    private function authorizeManage(Unit $unit): void
    {
        if (! $this->access->canManage($unit)) {
            throw new AuthorizationException;
        }
    }

    private function today(Unit $unit): string
    {
        return CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthorizationException;
    }
}
