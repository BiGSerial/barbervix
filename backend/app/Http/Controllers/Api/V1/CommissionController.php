<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Commission\ManageCommissionRule;
use App\Domain\Access\Permission;
use App\Domain\Agenda\AgendaAccess;
use App\Http\Controllers\Controller;
use App\Models\CommissionEntry;
use App\Models\CommissionRule;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Unit;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Comissão básica (1.8): demonstrativo e regras. Cálculo em Domain/Commission. */
final class CommissionController extends Controller
{
    public const MAX_DAYS = 62;

    public function __construct(private readonly TenantContext $context, private readonly AgendaAccess $agenda) {}

    /** Demonstrativo previsto × liberado (C13, C14). */
    public function statement(Request $request): JsonResponse
    {
        $this->authorizePermission(Permission::CommissionsOwn);
        $all = $this->context->can(Permission::CommissionsView);
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'unit_id' => ['sometimes', 'nullable', 'uuid'], 'professional_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $today = ManageCommissionRule::today(null);
        $from = $data['from'] ?? substr($today, 0, 8).'01';
        $to = $data['to'] ?? $today;
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > self::MAX_DAYS) {
            return $this->tooLong();
        }
        $units = Unit::query()->when($this->context->accessibleUnitIds() !== null, fn ($q) => $q->whereKey($this->context->accessibleUnitIds()))->orderBy('name')->get(['id', 'name']);
        $own = $all ? null : $this->agenda->ownProfessionalId();
        $notice = null;
        if (! $all && $own === null) {
            $notice = 'Seu acesso não está vinculado a um profissional. Peça à gerência para vincular.';
        }

        $entries = (! $all && $own === null) ? collect() : CommissionEntry::query()->with(['tab', 'professional'])
            ->whereBetween('business_date', [$from, $to])
            ->whereIn('unit_id', $units->pluck('id'))
            ->when(isset($data['unit_id']), fn ($q) => $q->where('unit_id', $data['unit_id']))
            ->when($own !== null, fn ($q) => $q->where('professional_id', $own))
            ->when($all && isset($data['professional_id']), fn ($q) => $q->where('professional_id', $data['professional_id']))
            ->orderBy('business_date')->orderBy('created_at')->get();

        $groups = $entries->groupBy('professional_id')->map(function ($rows) {
            $first = $rows->first();
            $active = $rows->where('status', '!=', CommissionEntry::CANCELLED);
            $expected = (int) $active->where('status', CommissionEntry::EXPECTED)->sum('amount_cents');
            $released = (int) $active->where('status', CommissionEntry::RELEASED)->sum('amount_cents');

            return [
                'professional' => ['id' => $first->professional_id, 'name' => $first->professional->display_name],
                'expected_cents' => $expected, 'expected_label' => Money::format($expected),
                'released_cents' => $released, 'released_label' => Money::format($released),
                'base_label' => Money::format((int) $active->sum('base_cents')),
                'without_rule' => $rows->whereNull('rule_id')->where('status', '!=', CommissionEntry::CANCELLED)->count(),
                'entries' => $rows->map(fn (CommissionEntry $e) => [
                    'id' => $e->id, 'date_label' => $e->business_date->format('d/m'), 'tab_label' => '#'.$e->tab->number,
                    'item' => $e->item_name, 'rule' => $e->rule_label, 'without_rule' => $e->rule_id === null && $e->rule_label === 'Sem regra',
                    'base_label' => Money::format($e->base_cents), 'amount_cents' => $e->amount_cents, 'amount_label' => Money::format($e->amount_cents),
                    'status' => $e->status, 'status_label' => $e->reversal_of ? 'Estorno '.mb_strtolower(CommissionEntry::statusLabel($e->status)) : CommissionEntry::statusLabel($e->status),
                ])->values()->all(),
            ];
        })->sortBy(fn ($g) => $g['professional']['name'])->values();

        $sum = fn (string $key) => (int) $groups->sum($key);

        return response()->json([
            'data' => [
                'period' => ['from' => $from, 'to' => $to, 'label' => CarbonImmutable::parse($from)->format('d/m/Y').' a '.CarbonImmutable::parse($to)->format('d/m/Y')],
                'totals' => ['expected_label' => Money::format($sum('expected_cents')), 'released_label' => Money::format($sum('released_cents'))],
                'professionals' => $groups,
                'notice' => $notice,
                'explanation' => 'Previsto: comanda paga, caixa ainda aberto. Liberado: caixa fechado e conferido. Base: valor líquido do serviço (com o desconto geral rateado, sem acréscimo).',
            ],
            'meta' => [
                'scope' => $all ? 'all' : 'own',
                'units' => $units->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(),
                'professionals' => $all ? Professional::query()->orderBy('display_name')->get(['id', 'display_name'])->map(fn (Professional $p) => ['id' => $p->id, 'name' => $p->display_name])->values() : [],
            ],
        ]);
    }

    public function rules(): JsonResponse
    {
        $this->authorizePermission(Permission::CommissionsManage);
        $today = ManageCommissionRule::today(null);
        $rules = CommissionRule::query()->with(['unit', 'professional', 'service'])
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', CarbonImmutable::parse($today)->subDays(90)->toDateString()))
            ->orderByDesc('valid_from')->get();

        return response()->json([
            'data' => $rules->map(fn (CommissionRule $r) => $this->present($r))->sortBy(fn ($r) => [$r['state'] === 'ended' ? 1 : 0, -$r['specificity']])->values(),
            'meta' => [
                'today' => $today,
                'units' => Unit::query()->orderBy('name')->get(['id', 'name'])->map(fn (Unit $u) => ['id' => $u->id, 'name' => $u->name])->values(),
                'professionals' => Professional::query()->where('status', 'active')->orderBy('display_name')->get(['id', 'display_name'])->map(fn (Professional $p) => ['id' => $p->id, 'name' => $p->display_name])->values(),
                'services' => Service::query()->where('status', 'active')->orderBy('name')->get(['id', 'name'])->map(fn (Service $s) => ['id' => $s->id, 'name' => $s->name])->values(),
                'explanation' => 'A regra mais específica vence: profissional + serviço, depois profissional, serviço, unidade e por fim a regra geral. Vale a data do atendimento.',
            ],
        ]);
    }

    public function store(Request $request, ManageCommissionRule $manage): JsonResponse
    {
        $this->authorizePermission(Permission::CommissionsManage);
        /** @var array{type: string, percent_bp?: int|null, amount_cents?: int|null, pays_courtesy?: bool, unit_id?: string|null, professional_id?: string|null, service_id?: string|null, valid_from: string} $data */
        $data = $request->validate([
            'type' => ['required', Rule::in([CommissionRule::PERCENT, CommissionRule::FIXED])],
            'percent_bp' => ['required_if:type,percent', 'nullable', 'integer', 'between:1,10000'],
            'amount_cents' => ['required_if:type,fixed', 'nullable', 'integer', 'between:1,1000000'],
            'pays_courtesy' => ['sometimes', 'boolean'],
            'unit_id' => ['nullable', 'uuid'], 'professional_id' => ['nullable', 'uuid'], 'service_id' => ['nullable', 'uuid'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
        ], [], ['percent_bp' => 'percentual', 'amount_cents' => 'valor', 'valid_from' => 'início']);

        return response()->json(['data' => $this->present($manage->create($data))], 201);
    }

    public function end(Request $request, string $rule, ManageCommissionRule $manage): JsonResponse
    {
        $this->authorizePermission(Permission::CommissionsManage);
        $data = $request->validate(['valid_until' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => $this->present($manage->end($this->find($rule), $data['valid_until']))]);
    }

    public function destroy(string $rule, ManageCommissionRule $manage): JsonResponse
    {
        $this->authorizePermission(Permission::CommissionsManage);
        $manage->delete($this->find($rule));

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function present(CommissionRule $r): array
    {
        $today = ManageCommissionRule::today($r->unit);
        $from = $r->valid_from->toDateString();
        $until = $r->valid_until?->toDateString();
        $state = $from > $today ? 'future' : ($until !== null && $until < $today ? 'ended' : 'current');

        return [
            'id' => $r->id, 'value_label' => $r->valueLabel(), 'label' => $r->label(),
            'scope' => [
                'unit' => $r->unit->name ?? 'Todas as unidades', 'professional' => $r->professional->display_name ?? 'Todos os profissionais',
                'service' => $r->service->name ?? 'Todos os serviços',
            ],
            'specificity' => $r->specificity(), 'pays_courtesy' => $r->pays_courtesy,
            'period_label' => $r->valid_from->format('d/m/Y').($until ? ' a '.$r->valid_until->format('d/m/Y') : ' em diante'),
            'state' => $state, 'state_label' => ['future' => 'Futura', 'ended' => 'Encerrada', 'current' => 'Vigente'][$state],
            'allowed_actions' => match ($state) {
                'future' => ['delete'],
                'current' => ['end'],
                default => [],
            },
        ];
    }

    private function find(string $id): CommissionRule
    {
        return CommissionRule::query()->with(['unit', 'professional', 'service'])->find($id) ?? throw new NotFoundHttpException;
    }

    private function tooLong(): JsonResponse
    {
        return response()->json(['error' => ['code' => 'period_too_long', 'message' => 'Escolha um período de até '.self::MAX_DAYS.' dias.', 'fields' => ['to' => ['Período longo demais.']]]], 422);
    }
}
