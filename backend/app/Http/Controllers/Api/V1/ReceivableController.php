<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Cash\ManageCash;
use App\Actions\Finance\ManageReceivables;
use App\Domain\Access\Permission;
use App\Domain\Cash\CashAccess;
use App\Domain\Finance\FinanceAccess;
use App\Domain\Finance\FinanceCategory;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Models\Receivable;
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
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Contas a receber (1.24). Regras em App\Actions\Finance\ManageReceivables. */
final class ReceivableController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly FinanceAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['sometimes', 'nullable', 'uuid'], 'client_id' => ['sometimes', 'nullable', 'uuid'],
            'view' => ['sometimes', Rule::in(['pending', 'overdue', 'received', 'cancelled', 'all'])],
            'source' => ['sometimes', 'nullable', Rule::in(array_keys(Receivable::SOURCES))],
        ]);
        $units = $this->units($data['unit_id'] ?? null);
        $unitIds = $units->modelKeys();
        $today = CarbonImmutable::now()->setTimezone($units->first()->timezone)->toDateString();
        $view = $data['view'] ?? 'pending';
        $rows = Receivable::query()->with(['unit', 'client'])->whereIn('unit_id', $unitIds)
            ->when($view === 'pending', fn ($q) => $q->where('status', Receivable::PENDING))
            ->when($view === 'overdue', fn ($q) => $q->where('status', Receivable::PENDING)->where('expected_on', '<', $today))
            ->when(in_array($view, ['received', 'cancelled'], true), fn ($q) => $q->where('status', $view))
            ->when(! empty($data['source']), fn ($q) => $q->where('source', $data['source']))
            ->when(! empty($data['client_id']), fn ($q) => $q->where('client_id', $data['client_id']))
            ->orderBy($view === 'received' ? 'received_on' : 'expected_on', $view === 'received' ? 'desc' : 'asc')->limit(500)->get();
        $pending = Receivable::query()->whereIn('unit_id', $unitIds)->where('status', Receivable::PENDING);
        $in7 = CarbonImmutable::parse($today)->addDays(7)->toDateString();

        return response()->json([
            'data' => $rows->map(fn (Receivable $r) => $this->row($r, $today))->values(),
            'meta' => [
                'summary' => [
                    'overdue' => $this->sum((clone $pending)->where('expected_on', '<', $today)),
                    'next_7_days' => $this->sum((clone $pending)->whereBetween('expected_on', [$today, $in7])),
                    'pending' => $this->sum(clone $pending),
                    'account_open' => $this->sum((clone $pending)->where('source', 'account')),
                ],
                'categories' => FinanceCategory::options('in'), 'sources' => collect(Receivable::SOURCES)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values(),
                'units' => $units->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name, 'can_manage' => $this->access->canManage($u)])->values(),
                'today' => $today, 'max_installments' => ManageReceivables::MAX_INSTALLMENTS,
            ],
        ]);
    }

    public function store(Request $request, ManageReceivables $manage): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'category' => ['required', Rule::in(array_map(fn (FinanceCategory $c) => $c->value, FinanceCategory::of('in')))],
            'description' => ['required', 'string', 'min:2', 'max:100'], 'amount_cents' => ['required', 'integer', 'between:1,100000000'],
            'competence' => ['required', 'date_format:Y-m'], 'expected_on' => ['required', 'date_format:Y-m-d'],
            'installments' => ['sometimes', 'integer', 'between:1,'.ManageReceivables::MAX_INSTALLMENTS],
            'counterparty_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('counterparties', 'id')->where('organization_id', $this->context->organizationId())],
            'financial_account_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('financial_accounts', 'id')->where('organization_id', $this->context->organizationId())],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
        ], [], ['category' => 'categoria', 'description' => 'descrição', 'amount_cents' => 'valor', 'competence' => 'competência', 'expected_on' => 'previsão']);
        $unit = $this->manageable((string) $data['unit_id']);
        $today = CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();

        return response()->json(['data' => array_map(fn (Receivable $r) => $this->row($r->load(['unit', 'client']), $today), $manage->create($unit, $data, $this->user($request)))], 201);
    }

    public function receive(Request $request, string $receivable, ManageReceivables $manage): JsonResponse
    {
        $model = $this->find($receivable);
        $this->manageable($model->unit_id);
        $data = $request->validate([
            'received_on' => ['required', 'date_format:Y-m-d'], 'received_cents' => ['sometimes', 'nullable', 'integer', 'between:1,100000000'],
            'partial' => ['sometimes', 'boolean'], 'note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'financial_account_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('financial_accounts', 'id')->where('organization_id', $this->context->organizationId())],
        ], [], ['received_on' => 'data do recebimento', 'received_cents' => 'valor recebido']);
        $saved = $manage->receive($model, [
            'received_on' => (string) $data['received_on'], 'received_cents' => isset($data['received_cents']) ? (int) $data['received_cents'] : null,
            'partial' => (bool) ($data['partial'] ?? false), 'note' => isset($data['note']) ? (string) $data['note'] : null,
            'financial_account_id' => isset($data['financial_account_id']) ? (string) $data['financial_account_id'] : null,
        ], $this->user($request));

        return response()->json(['data' => $this->row($saved->load(['unit', 'client']), $this->today($saved->unit))]);
    }

    public function receiveMany(Request $request, ManageReceivables $manage): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['uuid'], 'received_on' => ['required', 'date_format:Y-m-d']]);
        $models = Receivable::query()->whereKey($data['ids'])->get();
        if ($models->count() !== count(array_unique($data['ids']))) {
            throw new NotFoundHttpException;
        }
        foreach ($models->pluck('unit_id')->unique() as $unitId) {
            $this->manageable((string) $unitId);
        }

        return response()->json(['data' => ['received' => $manage->receiveMany(array_values(array_map('strval', $data['ids'])), (string) $data['received_on'], $this->user($request))]]);
    }

    public function unreceive(Request $request, string $receivable, ManageReceivables $manage): JsonResponse
    {
        $model = $this->find($receivable);
        $this->manageable($model->unit_id);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [], ['reason' => 'motivo'])['reason'];

        return response()->json(['data' => $this->row($manage->unreceive($model, $reason)->load(['unit', 'client']), $this->today($model->unit))]);
    }

    public function cancel(Request $request, string $receivable, ManageReceivables $manage): JsonResponse
    {
        $model = $this->find($receivable);
        $this->manageable($model->unit_id);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [], ['reason' => 'motivo'])['reason'];

        return response()->json(['data' => $this->row($manage->cancel($model, $reason)->load(['unit', 'client']), $this->today($model->unit))]);
    }

    /** F26: fiado recebido no balcão, com o caixa aberto (permissão de operar o caixa). */
    public function receiveAtCash(Request $request, string $receivable, ManageReceivables $manage, ManageCash $cash, CashAccess $cashAccess): JsonResponse
    {
        $model = Receivable::query()->with('unit')->find($receivable) ?? throw new NotFoundHttpException;
        if ($this->context->accessibleUnit($model->unit_id) === null || ! $cashAccess->canOperate($model->unit)) {
            throw new NotFoundHttpException;
        }
        $data = $request->validate(['method_id' => ['required', 'uuid'], 'request_id' => ['required', 'uuid']]);
        $method = PaymentMethod::query()->where('unit_id', $model->unit_id)->whereKey($data['method_id'])->first()
            ?? throw new BusinessRuleException('invalid_payment', 'Forma de pagamento inválida.', 422, ['method_id' => ['Forma inválida.']]);
        $saved = $manage->receiveAtCash($model, $method, (string) $data['request_id'], $cash);

        return response()->json(['data' => $this->row($saved->load(['unit', 'client']), $this->today($saved->unit))]);
    }

    /** @return array<string, mixed> */
    private function row(Receivable $r, string $today): array
    {
        $overdue = $r->status === Receivable::PENDING && $r->expected_on->toDateString() < $today;
        $manage = $this->access->canManage($r->unit);
        $label = fn (?int $c) => $c === null ? null : Money::format($c);

        return [
            'id' => $r->id, 'unit' => ['id' => $r->unit_id, 'name' => $r->unit->name],
            'source' => $r->source, 'source_label' => Receivable::SOURCES[$r->source] ?? $r->source,
            'category_label' => $r->category !== null ? FinanceCategory::from($r->category)->label() : null,
            'description' => $r->description, 'client' => $r->client?->name,
            'gross_label' => $label($r->gross_cents), 'fee_label' => $r->fee_cents !== 0 ? $label($r->fee_cents) : null,
            'net_cents' => $r->net_cents, 'net_label' => $label($r->net_cents),
            'fee_percent_label' => $r->fee_bp > 0 ? number_format($r->fee_bp / 100, 2, ',', '.').'%' : null,
            'competence_label' => $r->competence->format('m/Y'), 'expected_on' => $r->expected_on->toDateString(), 'expected_label' => $r->expected_on->format('d/m/Y'),
            'installment_label' => $r->installments ? "{$r->installment}/{$r->installments}" : null,
            'status' => $r->status, 'overdue' => $overdue,
            'status_label' => match (true) {
                $overdue => 'Atrasada', $r->status === Receivable::RECEIVED => 'Recebido', $r->status === Receivable::CANCELLED => 'Cancelado', default => 'Pendente',
            },
            'received' => $r->status === Receivable::RECEIVED ? ['on_label' => $r->received_on?->format('d/m/Y'), 'amount_label' => $label($r->received_cents), 'at_cash' => $r->received_payment_id !== null] : null,
            'is_reversal' => $r->reversal_of !== null, 'cancel_reason' => $r->cancel_reason, 'note' => $r->note,
            'allowed_actions' => array_values(array_filter([
                $manage && $r->status === Receivable::PENDING ? 'receive' : null,
                $manage && $r->status === Receivable::PENDING && $r->source !== 'card' && $r->reversal_of === null ? 'cancel' : null,
                $manage && $r->status === Receivable::RECEIVED && $r->received_payment_id === null ? 'unreceive' : null,
                $r->status === Receivable::PENDING && $r->source === 'account' && $r->net_cents > 0 && $this->context->can(Permission::CashOperate) ? 'receive_at_cash' : null,
            ])),
        ];
    }

    /** @return array{count: int, label: string} */
    private function sum(mixed $query): array
    {
        return ['count' => (int) $query->count(), 'label' => Money::format((int) $query->sum('net_cents'))];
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

    private function find(string $id): Receivable
    {
        $r = Receivable::query()->with('unit')->find($id);
        if ($r === null || ! $this->access->canView($r->unit)) {
            throw new NotFoundHttpException;
        }

        return $r;
    }

    private function manageable(string $unitId): Unit
    {
        $unit = $this->context->accessibleUnit($unitId) ?? throw new NotFoundHttpException;
        if (! $this->access->canManage($unit)) {
            throw new AuthorizationException;
        }

        return $unit;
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
