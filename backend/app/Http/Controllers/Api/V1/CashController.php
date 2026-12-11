<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Cash\ManageCash;
use App\Domain\Cash\CashAccess;
use App\Domain\Cash\PaymentPlan;
use App\Domain\Tabs\TabAccess;
use App\Domain\Tabs\TabTotals;
use App\Http\Controllers\Controller;
use App\Http\Resources\CashSessionResource;
use App\Http\Resources\TabResource;
use App\Models\CashSession;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Tab;
use App\Models\TabItem;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Caixa e pagamentos registrados (1.7). Regras em ManageCash/PaymentPlan; aqui só validação e saída. */
final class CashController extends Controller
{
    private const SESSION_WITH = ['unit', 'opener', 'closer', 'movements.author', 'payments.author', 'payments.tab.client', 'counts'];

    private const TAB_WITH = ['unit', 'visit', 'client', 'professional', 'items.professional', 'payments.author'];

    public function __construct(private readonly TenantContext $context, private readonly CashAccess $access) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['sometimes', 'uuid']]);
        $units = array_values(array_filter(
            Unit::query()->where('status', 'active')->when($this->context->accessibleUnitIds() !== null, fn ($q) => $q->whereKey($this->context->accessibleUnitIds()))
                ->orderBy('name')->get()->all(),
            fn (Unit $u) => $this->access->canOperate($u),
        ));
        if ($units === []) {
            throw new AccessDeniedHttpException;
        }
        $unit = isset($data['unit_id']) ? collect($units)->firstWhere('id', $data['unit_id']) : $units[0];
        if (! $unit instanceof Unit) {
            throw new NotFoundHttpException;
        }
        $session = CashSession::query()->with(self::SESSION_WITH)->where('unit_id', $unit->id)->where('status', CashSession::OPEN)->first();
        $pending = Tab::query()->with(['unit', 'visit', 'client', 'professional', 'items'])->where('unit_id', $unit->id)
            ->where('status', Tab::CLOSED)->orderBy('closed_at')->limit(100)->get();
        $history = $this->access->canManage($unit)
            ? CashSession::query()->with(['unit', 'opener', 'closer', 'counts'])->where('unit_id', $unit->id)->where('status', CashSession::CLOSED)->orderByDesc('closed_at')->limit(10)->get()
            : collect();

        $pendingOut = $pending->map(function (Tab $t) use ($request) {
            $r = new TabResource($t);
            $r->summary = true;

            return $r->toArray($request);
        })->values();
        $pendingCents = (int) $pendingOut->sum('total_cents');

        return response()->json([
            'data' => [
                'unit' => ['id' => $unit->id, 'name' => $unit->name],
                // 1.36: resumo para quem opera o caixa. Sem valores recebidos por forma: a contagem do fechamento é às cegas.
                'summary' => $this->summary($unit, $session, $pendingOut->count(), $pendingCents),
                'session' => $session ? (new CashSessionResource($session))->toArray($request) : null,
                'pending_tabs' => $pendingOut,
                'payment_methods' => PaymentMethod::query()->where('unit_id', $unit->id)->where('active', true)->orderBy('position')->get(['id', 'name', 'kind']),
                'history' => $history->map(function (CashSession $s) use ($request) {
                    $r = new CashSessionResource($s);
                    $r->summary = true;

                    return $r->toArray($request);
                })->values(),
                'allowed_actions' => $session === null ? ['open'] : [],
                'notice' => 'Formas de pagamento apenas registradas pelo caixa. Sem integração com Pix, cartão ou banco.',
            ],
            'meta' => ['units' => array_map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name], $units)],
        ]);
    }

    /** @return array<string, mixed> */
    private function summary(Unit $unit, ?CashSession $session, int $pendingCount, int $pendingCents): array
    {
        $now = CarbonImmutable::now();
        $inService = Tab::query()->where('unit_id', $unit->id)->where('status', Tab::OPEN)->count();
        $payments = $session?->payments->where('kind', 'payment') ?? collect();
        $minutes = $session ? (int) CarbonImmutable::instance($session->opened_at)->diffInMinutes($now) : 0;

        return [
            'pending_count' => $pendingCount,
            'pending_total_label' => Money::format($pendingCents),
            'open_tabs_count' => $inService,
            'payments_count' => $payments->count(),
            'paid_tabs_count' => $payments->pluck('tab_id')->unique()->count(),
            'open_for_label' => $session ? ($minutes < 60 ? "há {$minutes} min" : 'há '.intdiv($minutes, 60).' h'.($minutes % 60 ? ' '.($minutes % 60).' min' : '')) : null,
            'opened_time' => $session ? CarbonImmutable::instance($session->opened_at)->setTimezone($unit->timezone)->format('H:i') : null,
        ];
    }

    public function open(Request $request, ManageCash $cash): JsonResponse
    {
        $data = $request->validate(['unit_id' => ['required', 'uuid'], 'opening_cents' => ['required', 'integer', 'between:0,'.ManageCash::MAX_AMOUNT_CENTS]]);
        $unit = $this->context->accessibleUnit($data['unit_id']) ?? throw new NotFoundHttpException;

        return (new CashSessionResource($cash->open($unit, (int) $data['opening_cents'])->load(self::SESSION_WITH)))->response()->setStatusCode(201);
    }

    public function session(string $session): CashSessionResource
    {
        return new CashSessionResource($this->findSession($session));
    }

    public function movement(Request $request, string $session, ManageCash $cash): CashSessionResource
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['supply', 'withdrawal'])],
            'amount_cents' => ['required', 'integer', 'between:1,'.ManageCash::MAX_AMOUNT_CENTS],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ], [], ['amount_cents' => 'valor', 'reason' => 'motivo']);
        $model = $this->findSession($session);
        $cash->movement($model, $data['kind'], (int) $data['amount_cents'], $data['reason']);

        return new CashSessionResource($model->fresh(self::SESSION_WITH));
    }

    public function close(Request $request, string $session, ManageCash $cash): CashSessionResource
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'counts' => ['present', 'array', 'max:20'],
            'counts.*.method_id' => ['required', 'uuid'],
            'counts.*.informed_cents' => ['required', 'integer', 'between:0,'.(ManageCash::MAX_AMOUNT_CENTS * 10)],
            'counts.*.justification' => ['nullable', 'string', 'max:200'],
        ]);
        $model = $this->findSession($session);
        $counts = [];
        foreach ($data['counts'] as $row) {
            $counts[(string) $row['method_id']] = ['informed_cents' => (int) $row['informed_cents'], 'justification' => $row['justification'] ?? null];
        }

        return new CashSessionResource($cash->close($model, (string) $data['request_id'], $counts)->fresh(self::SESSION_WITH) ?? $model);
    }

    public function preview(Request $request, string $tab): JsonResponse
    {
        $model = $this->findTab($tab);
        $plan = PaymentPlan::build($model, $this->parts($request));

        return response()->json(['data' => [
            'total_cents' => $plan->total, 'total_label' => Money::format($plan->total),
            'paid_label' => Money::format($plan->paid),
            'remaining_cents' => $plan->remaining(),
            'remaining_label' => $plan->remaining() >= 0 ? Money::format($plan->remaining()) : '− '.Money::format(-$plan->remaining()),
            'change_cents' => $plan->change, 'change_label' => Money::format($plan->change),
            'errors' => (object) $plan->errors,
            'valid' => $plan->isValid(),
        ]]);
    }

    public function pay(Request $request, string $tab, ManageCash $cash): TabResource
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'request_id' => ['required', 'uuid']]);
        $model = $this->findTab($tab);
        $cash->pay($model, (int) $data['version'], (string) $data['request_id'], $this->parts($request));

        return new TabResource($model->fresh(self::TAB_WITH) ?? $model);
    }

    public function refund(Request $request, string $tab, ManageCash $cash): TabResource
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'request_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:3', 'max:200']], [], ['reason' => 'motivo']);
        $model = $this->findTab($tab);
        $cash->refund($model, (int) $data['version'], (string) $data['request_id'], (string) $data['reason']);

        return new TabResource($model->fresh(self::TAB_WITH) ?? $model);
    }

    /** Recibo (F18): não fiscal; formas informadas pelo caixa. */
    public function receipt(string $tab): JsonResponse
    {
        $model = $this->findTab($tab);
        if ($model->status !== Tab::PAID) {
            throw new NotFoundHttpException;
        }
        $tz = $model->unit->timezone;
        $totals = TabTotals::of($model);
        $org = $this->context->organization();
        $payments = $model->payments->where('kind', 'payment')->values();

        return response()->json(['data' => [
            'organization' => ['name' => $org->publicName(), 'legal_name' => $org->name, 'logo_url' => $org->branding()['logo_url']],
            'unit' => ['name' => $model->unit->name, 'address' => trim(implode(' · ', array_filter([$model->unit->address_line, $model->unit->city, $model->unit->state])))],
            'number' => '#'.$model->number,
            'date_label' => CarbonImmutable::instance($model->paid_at ?? now())->setTimezone($tz)->format('d/m/Y H:i'),
            'client' => $model->personName(),
            'items' => $model->items->map(fn (TabItem $i) => [
                'name' => ($i->quantity > 1 ? $i->quantity.'× ' : '').$i->name, 'professional' => $i->professional?->display_name,
                'gross_label' => Money::format($i->grossCents()),
                'adjust_label' => $i->courtesy ? 'Cortesia' : ($i->discount_cents > 0 ? '− '.Money::format($i->discount_cents) : null),
            ])->values(),
            'totals' => [
                ['label' => 'Serviços', 'value' => Money::format($totals->gross)],
                ...($totals->itemDiscounts + $totals->courtesies > 0 ? [['label' => 'Descontos e cortesias', 'value' => '− '.Money::format($totals->itemDiscounts + $totals->courtesies)]] : []),
                ...($totals->discount > 0 ? [['label' => 'Desconto', 'value' => '− '.Money::format($totals->discount)]] : []),
                ...($totals->surcharge > 0 ? [['label' => 'Acréscimo', 'value' => '+ '.Money::format($totals->surcharge)]] : []),
            ],
            'total_label' => Money::format((int) $model->paid_total_cents),
            'payments' => $payments->map(fn (Payment $p) => [
                'method' => $p->method_name, 'amount_label' => Money::format($p->amount_cents),
                'received_label' => $p->change_cents > 0 ? Money::format((int) $p->received_cents) : null,
                'change_label' => $p->change_cents > 0 ? Money::format($p->change_cents) : null,
                'reference' => $p->reference,
            ])->all(),
            'notice' => 'Formas de pagamento informadas pelo caixa. Não é documento fiscal.',
        ]]);
    }

    /** @return list<array{method_id: string, amount_cents: int, received_cents?: int|null, reference?: string|null, due_on?: string|null}> */
    private function parts(Request $request): array
    {
        $data = $request->validate([
            'parts' => ['present', 'array', 'max:'.PaymentPlan::MAX_PARTS],
            'parts.*.method_id' => ['required', 'uuid'],
            'parts.*.amount_cents' => ['required', 'integer', 'between:0,'.ManageCash::MAX_AMOUNT_CENTS],
            'parts.*.received_cents' => ['nullable', 'integer', 'between:0,'.(ManageCash::MAX_AMOUNT_CENTS + PaymentPlan::MAX_CHANGE_CENTS)],
            'parts.*.reference' => ['nullable', 'string', 'max:40'],
            'parts.*.due_on' => ['nullable', 'date_format:Y-m-d'], // fiado (F24)
        ], [], ['parts.*.amount_cents' => 'valor', 'parts.*.received_cents' => 'valor recebido', 'parts.*.reference' => 'referência', 'parts.*.due_on' => 'vencimento']);

        return array_values(array_map(fn ($p) => [
            'method_id' => (string) $p['method_id'], 'amount_cents' => (int) $p['amount_cents'],
            'received_cents' => isset($p['received_cents']) ? (int) $p['received_cents'] : null, 'reference' => isset($p['reference']) ? (string) $p['reference'] : null,
            'due_on' => isset($p['due_on']) ? (string) $p['due_on'] : null,
        ], $data['parts']));
    }

    private function findSession(string $id): CashSession
    {
        $session = CashSession::query()->with(self::SESSION_WITH)->find($id);
        if ($session === null || ! $this->access->canOperate($session->unit)) {
            throw new NotFoundHttpException;
        }

        return $session;
    }

    private function findTab(string $id): Tab
    {
        $tab = Tab::query()->with(self::TAB_WITH)->find($id);
        if ($tab === null || ! app(TabAccess::class)->canView($tab)) {
            throw new NotFoundHttpException;
        }

        return $tab;
    }
}
