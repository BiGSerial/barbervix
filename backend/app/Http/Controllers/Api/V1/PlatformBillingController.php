<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Platform\ManageInvoices;
use App\Actions\Platform\ManagePlans;
use App\Actions\Platform\ManageSubscription;
use App\Actions\Platform\SetDemoOwnerPassword;
use App\Domain\Billing\BillingStatus;
use App\Domain\Usage\UsageMeter;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Painel BarberVix, 1.38: planos, assinatura, cobranças e consumo de cada cliente (barbearia).
 * Situação, rótulos, totais e ações possíveis vêm daqui; a interface só desenha.
 */
final class PlatformBillingController extends Controller
{
    public function plans(): JsonResponse
    {
        $inUse = Subscription::query()->selectRaw('plan_id, count(*) as total')->groupBy('plan_id')->pluck('total', 'plan_id');

        return response()->json(['data' => Plan::query()->orderByDesc('active')->orderBy('monthly_price_cents')->get()
            ->map(fn (Plan $p) => self::plan($p) + ['clients' => (int) ($inUse[$p->id] ?? 0)])->values()]);
    }

    public function savePlan(Request $request, ManagePlans $plans, ?string $plan = null): JsonResponse
    {
        $model = $plan === null ? null : Plan::query()->findOrFail($plan);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60', Rule::unique(Tenancy::central().'.plans', 'name')->ignore($model?->id)],
            'monthly_price_cents' => ['required', 'integer', 'between:0,100000000'],
            'max_units' => ['nullable', 'integer', 'between:1,500'],
            'max_professionals' => ['nullable', 'integer', 'between:1,5000'],
            'max_storage_mb' => ['nullable', 'integer', 'between:1,10000000'],
            'max_emails_month' => ['nullable', 'integer', 'between:1,10000000'],
            'includes_customization' => ['required', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $saved = $plans->save($this->actor($request), $model, $data);

        return response()->json(['data' => self::plan($saved)], $model === null ? 201 : 200);
    }

    /** Ficha do cliente: assinatura, situação, cobranças, consumo e (demo) acessos. */
    public function account(string $organization, SetDemoOwnerPassword $demo): JsonResponse
    {
        $org = Organization::query()->findOrFail($organization);

        return response()->json(['data' => $this->accountOf($org, $demo)]);
    }

    public function saveSubscription(Request $request, string $organization, ManageSubscription $subscriptions, SetDemoOwnerPassword $demo): JsonResponse
    {
        $org = Organization::query()->findOrFail($organization);
        $data = $request->validate([
            'plan_id' => ['required', 'uuid', Rule::exists(Tenancy::central().'.plans', 'id')],
            'price_cents' => ['nullable', 'integer', 'between:0,100000000'],
            'billing_day' => ['required', 'integer', 'between:1,28'],
            'starts_on' => ['required', 'date_format:Y-m'],
            'grace_until' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $data['starts_on'] .= '-01';
        $subscriptions->save($this->actor($request), $org, $data);

        return response()->json(['data' => $this->accountOf($org->refresh(), $demo)]);
    }

    public function generateInvoice(Request $request, string $organization, ManageInvoices $invoices, SetDemoOwnerPassword $demo): JsonResponse
    {
        $org = Organization::query()->findOrFail($organization);
        $invoices->generateCurrent($this->actor($request), $org);

        return response()->json(['data' => $this->accountOf($org, $demo)]);
    }

    public function invoiceAction(Request $request, string $invoice, string $action, ManageInvoices $invoices, SetDemoOwnerPassword $demo): JsonResponse
    {
        $model = Invoice::query()->findOrFail($invoice);
        $actor = $this->actor($request);
        match ($action) {
            'pay' => (function () use ($request, $invoices, $actor, $model) {
                $data = $request->validate([
                    'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.BillingStatus::today()->toDateString()],
                    'method' => ['required', Rule::in(array_keys(Invoice::METHODS))],
                    'reference' => ['nullable', 'string', 'max:120'],
                ]);
                $invoices->pay($actor, $model, $data['paid_on'], $data['method'], $data['reference'] ?? null);
            })(),
            'reopen', 'void' => (function () use ($request, $invoices, $actor, $model, $action) {
                $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']])['reason']);
                $action === 'void' ? $invoices->void($actor, $model, $reason) : $invoices->reopen($actor, $model, $reason);
            })(),
            default => abort(404),
        };

        return response()->json(['data' => $this->accountOf(Organization::query()->findOrFail($model->organization_id), $demo)]);
    }

    public function demoOwnerPassword(Request $request, string $organization, SetDemoOwnerPassword $demo): JsonResponse
    {
        $org = Organization::query()->findOrFail($organization);
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'max:72']]);
        $demo($this->actor($request), $org, $data['password']);

        return response()->json(['data' => ['message' => 'Senha do dono da demonstração definida.']]);
    }

    /**
     * Resumo do painel: clientes, previsto e recebido no mês, em atraso.
     *
     * @return array<string, mixed>
     */
    public static function summary(): array
    {
        $today = BillingStatus::today();
        $period = $today->startOfMonth()->toDateString();
        $real = Organization::query()->where('demo', false)->select('id');
        $month = Invoice::query()->whereIn('organization_id', $real)->where('period', $period)->where('status', '!=', Invoice::VOID);
        $overdue = Invoice::query()->whereIn('organization_id', $real)->where('status', Invoice::OPEN)->where('due_on', '<', $today->toDateString());
        $subs = Subscription::query()->with('plan')->whereIn('organization_id', Organization::query()->where('demo', false)->where('status', Organization::STATUS_ACTIVE)->select('id'))->get();

        return [
            'clients' => Organization::query()->where('demo', false)->count(),
            'with_plan' => $subs->count(),
            'monthly_recurring_cents' => $subs->sum(fn (Subscription $s) => $s->monthlyCents()),
            'month_label' => self::monthName($today->month).' de '.$today->year,
            'month_billed_cents' => (int) (clone $month)->sum('amount_cents'),
            'month_received_cents' => (int) (clone $month)->where('status', Invoice::PAID)->sum('amount_cents'),
            'overdue_cents' => (int) (clone $overdue)->sum('amount_cents'),
            'overdue_clients' => (clone $overdue)->distinct()->count('organization_id'),
        ];
    }

    /**
     * Situação de pagamento e plano para a linha da lista.
     *
     * @return array{plan: array{name: string, monthly_cents: int}|null, billing: array{state: string, label: string, tone: string}}
     */
    public static function listInfo(Organization $o): array
    {
        $status = BillingStatus::of($o);
        [$label, $tone] = $status->label();
        $sub = Subscription::query()->with('plan')->where('organization_id', $o->id)->first();

        return [
            'plan' => $sub === null ? null : ['name' => $sub->plan->name, 'monthly_cents' => $sub->monthlyCents()],
            'billing' => ['state' => $status->state, 'label' => $label, 'tone' => $tone],
        ];
    }

    /** @return array<string, mixed> */
    private function accountOf(Organization $org, SetDemoOwnerPassword $demo): array
    {
        $status = BillingStatus::of($org);
        [$label, $tone] = $status->label();
        $sub = Subscription::query()->with('plan')->where('organization_id', $org->id)->first();
        $invoices = Invoice::query()->where('organization_id', $org->id)->orderByDesc('period')->limit(24)->get();

        return [
            'organization_id' => $org->id,
            'billable' => ! $org->demo,
            'billing' => [
                'state' => $status->state, 'label' => $label, 'tone' => $tone,
                'oldest_due' => $status->oldestDue?->toDateString(),
                'days_overdue' => $status->daysOverdue,
                'read_only_on' => $status->readOnlyOn?->toDateString(),
                'overdue_cents' => $status->overdueCents,
                'rules' => 'Aviso ao dono com '.config('billing.warn_after_days').' dias de atraso; só consulta com '.config('billing.read_only_after_days').' dias.',
            ],
            'subscription' => $sub === null ? null : [
                'plan' => self::plan($sub->plan),
                'price_cents' => $sub->price_cents,
                'monthly_cents' => $sub->monthlyCents(),
                'billing_day' => $sub->billing_day,
                'starts_on' => $sub->starts_on->format('Y-m'),
                'grace_until' => $sub->grace_until?->toDateString(),
                'notes' => $sub->notes,
            ],
            'invoices' => $invoices->map(fn (Invoice $i) => [
                'id' => $i->id,
                'period' => $i->period->format('Y-m'),
                'period_label' => self::monthName($i->period->month).'/'.$i->period->year,
                'plan_name' => $i->plan_name,
                'amount_cents' => $i->amount_cents,
                'due_on' => $i->due_on->toDateString(),
                'status' => $i->status,
                'status_label' => match (true) {
                    $i->status === Invoice::PAID => 'Paga',
                    $i->status === Invoice::VOID => 'Cancelada',
                    $i->due_on->toDateString() < BillingStatus::today()->toDateString() => 'Vencida',
                    default => 'Em aberto',
                },
                'status_tone' => match (true) {
                    $i->status === Invoice::PAID => 'success',
                    $i->status === Invoice::VOID => 'neutral',
                    $i->due_on->toDateString() < BillingStatus::today()->toDateString() => 'danger',
                    default => 'warn',
                },
                'paid_on' => $i->paid_on?->toDateString(),
                'method_label' => $i->method === null ? null : (Invoice::METHODS[$i->method] ?? $i->method),
                'reference' => $i->reference,
                'void_reason' => $i->void_reason,
                'allowed_actions' => match ($i->status) {
                    Invoice::OPEN => ['pay', 'void'],
                    Invoice::PAID => ['reopen'],
                    default => [],
                },
            ])->values(),
            'methods' => collect(Invoice::METHODS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'usage' => $this->usage($org, $sub?->plan),
            'demo_access' => $org->demo ? [...$demo->accesses($org), 'staff_password_note' => 'A equipe fictícia volta para a senha padrão a cada restauração.'] : null,
            // 1.39: excluída não muda mais; só as cobranças antigas seguem (pagar, desfazer, cancelar).
            'allowed_actions' => $org->closed_at !== null ? [] : array_values(array_filter([
                $org->demo ? null : 'save_subscription',
                $sub !== null ? 'generate_invoice' : null,
                $org->demo ? 'set_demo_password' : null,
            ])),
        ];
    }

    /**
     * U: últimos 30 dias + retrato mais recente + total do mês comparado aos limites do plano.
     *
     * @return array<string, mixed>
     */
    private function usage(Organization $org, ?Plan $plan): array
    {
        $today = BillingStatus::today();
        $rows = Tenancy::centralDb()->table('organization_usage_daily')->where('organization_id', $org->id)
            ->where('day', '>=', $today->subDays(29)->toDateString())->orderBy('day')->get()->keyBy(fn ($r) => substr((string) $r->day, 0, 10));
        $days = [];
        for ($d = $today->subDays(29); $d->lessThanOrEqualTo($today); $d = $d->addDay()) {
            $key = $d->toDateString();
            $row = $rows[$key] ?? null;
            // Hoje: soma o que ainda está só no cache (U7).
            $live = $key === $today->toDateString();
            $days[] = [
                'day' => $key,
                'label' => $d->format('d/m'),
                'api_requests' => max((int) ($row->api_requests ?? 0), $live ? UsageMeter::read($org->id, $key, 'api_requests') : 0),
                'site_views' => max((int) ($row->site_views ?? 0), $live ? UsageMeter::read($org->id, $key, 'site_views') : 0),
                'active_users' => max((int) ($row->active_users ?? 0), $live ? UsageMeter::read($org->id, $key, 'active_users') : 0),
                'emails_sent' => max((int) ($row->emails_sent ?? 0), $live ? UsageMeter::read($org->id, $key, 'emails_sent') : 0),
            ];
        }
        $monthStart = $today->startOfMonth()->toDateString();
        $month = collect($days)->filter(fn ($d) => $d['day'] >= $monthStart);
        $emailsMonth = (int) Tenancy::centralDb()->table('organization_usage_daily')->where('organization_id', $org->id)
            ->where('day', '>=', $monthStart)->where('day', '<', $today->toDateString())->sum('emails_sent')
            + (int) $month->firstWhere('day', $today->toDateString())['emails_sent'];
        $snap = Tenancy::centralDb()->table('organization_usage_daily')->where('organization_id', $org->id)
            ->whereNotNull('units')->orderByDesc('day')->first();
        $limit = fn (?int $used, ?int $max, string $unit) => [
            'used' => $used, 'max' => $max, 'unit' => $unit,
            'over' => $used !== null && $max !== null && $used > $max,
        ];
        $storageMb = $snap === null ? null : (int) ceil(((int) $snap->storage_bytes) / 1048576);

        return [
            'days' => $days,
            'month' => [
                'api_requests' => $month->sum('api_requests'),
                'site_views' => $month->sum('site_views'),
                'emails_sent' => $emailsMonth,
            ],
            'measured_on' => $snap === null ? null : substr((string) $snap->day, 0, 10),
            'database_mb' => $snap === null || $snap->database_bytes === null ? null : round(((int) $snap->database_bytes) / 1048576, 1),
            'limits' => [
                'units' => $limit($snap === null ? null : (int) $snap->units, $plan?->max_units, 'unidades'),
                'professionals' => $limit($snap === null ? null : (int) $snap->professionals, $plan?->max_professionals, 'profissionais'),
                'storage' => $limit($storageMb, $plan?->max_storage_mb, 'MB'),
                'emails' => $limit($emailsMonth, $plan?->max_emails_month, 'e-mails no mês'),
            ],
            'product' => $snap === null ? null : [
                'appointments_month' => (int) $snap->appointments_month,
                'tabs_closed_month' => (int) $snap->tabs_closed_month,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function plan(Plan $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'monthly_price_cents' => $p->monthly_price_cents,
            'max_units' => $p->max_units, 'max_professionals' => $p->max_professionals,
            'max_storage_mb' => $p->max_storage_mb, 'max_emails_month' => $p->max_emails_month,
            'includes_customization' => $p->includes_customization, 'active' => $p->active,
        ];
    }

    private static function monthName(int $month): string
    {
        return ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'][$month - 1];
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
