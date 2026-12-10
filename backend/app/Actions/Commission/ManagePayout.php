<?php

namespace App\Actions\Commission;

use App\Audit\AuditLogger;
use App\Domain\Commission\PayoutDocument;
use App\Domain\Contracts\ContractKind;
use App\Domain\Ledger\LedgerPostings;
use App\Exceptions\BusinessRuleException;
use App\Models\CommissionEntry;
use App\Models\CommissionPayout;
use App\Models\Professional;
use App\Models\ProfessionalAdjustment;
use App\Models\ProfessionalConsumption;
use App\Models\TabItem;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Acerto da comissão: prévia, emissão do recibo e cancelamento (1.14, R2–R8). Permissão checada no controller. */
final class ManagePayout
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @return array<string, mixed> */
    public function preview(Unit $unit, Professional $professional, string $until): array
    {
        $this->assertUntil($unit, $until);
        $entries = $this->available($unit, $professional, $until)->get(['business_date', 'amount_cents']);
        $expected = (int) CommissionEntry::query()->where('unit_id', $unit->id)->where('professional_id', $professional->id)
            ->where('status', CommissionEntry::EXPECTED)->whereNull('payout_id')->where('business_date', '<=', $until)->sum('amount_cents');
        $total = (int) $entries->sum('amount_cents');
        // Vales e bônus vêm só do que foi registrado na conta do profissional (K19).
        $adjustments = $this->openAdjustments($unit, $professional, $until)->get(['kind', 'amount_cents']);
        $bonus = (int) $adjustments->where('kind', ProfessionalAdjustment::BONUS)->sum('amount_cents');
        $advance = (int) $adjustments->where('kind', ProfessionalAdjustment::ADVANCE)->sum('amount_cents');
        $consumptions = $this->openConsumption($unit, $professional, $until)->get(['total_cents']);
        $consumption = (int) $consumptions->sum('total_cents');
        $net = $total + $bonus - $advance - $consumption;
        $problem = $this->problem($entries->isEmpty(), $bonus, $consumption, $net);

        return [
            'consumption_count' => $consumptions->count(), 'consumption_cents' => $consumption, 'consumption_label' => Money::format($consumption),
            'adjustment_count' => $adjustments->count(),
            'bonus_label' => Money::format($bonus), 'advance_label' => Money::format($advance),
            'net_cents' => $net, 'net_label' => Money::format($net),
            'can_issue' => $problem === null, 'problem' => $problem,
            'count' => $entries->count(),
            'from' => $entries->min('business_date')?->toDateString(),
            'to' => $entries->max('business_date')?->toDateString(),
            'commission_cents' => $total, 'commission_label' => Money::format($total),
            'expected_cents' => $expected, 'expected_label' => Money::format($expected),
            'notice' => $expected > 0 ? Money::format($expected).' ainda estão previstos (caixa aberto) e não entram neste acerto.' : null,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function create(Unit $unit, Professional $professional, array $data, User $actor): CommissionPayout
    {
        $until = (string) $data['until'];
        $this->assertUntil($unit, $until);
        $paidOn = (string) $data['paid_on'];
        if ($paidOn > $this->today($unit)) {
            throw new BusinessRuleException('invalid_paid_on', 'A data do pagamento não pode ser futura.', 422, ['paid_on' => ['Data futura.']]);
        }

        return DB::transaction(function () use ($unit, $professional, $data, $actor, $until, $paidOn) {
            /** @var Collection<int, CommissionEntry> $entries */
            $entries = $this->available($unit, $professional, $until)->lockForUpdate()->get();
            /** @var Collection<int, ProfessionalConsumption> $consumptions */
            $consumptions = $this->openConsumption($unit, $professional, $until)->lockForUpdate()->get();
            /** @var Collection<int, ProfessionalAdjustment> $adjustments */
            $adjustments = $this->openAdjustments($unit, $professional, $until)->lockForUpdate()->get();
            if (isset($data['expected_count']) && (int) $data['expected_count'] !== $entries->count()) {
                throw new BusinessRuleException('entries_changed', 'Os lançamentos mudaram desde a prévia. Confira de novo.', 409);
            }
            $commission = (int) $entries->sum('amount_cents');
            $bonus = (int) $adjustments->where('kind', ProfessionalAdjustment::BONUS)->sum('amount_cents');
            $advance = (int) $adjustments->where('kind', ProfessionalAdjustment::ADVANCE)->sum('amount_cents');
            if ((isset($data['expected_consumption']) && (int) $data['expected_consumption'] !== $consumptions->count())
                || (isset($data['expected_adjustments']) && (int) $data['expected_adjustments'] !== $adjustments->count())) {
                throw new BusinessRuleException('entries_changed', 'A conta do profissional mudou desde a prévia. Confira de novo.', 409);
            }
            $consumption = (int) $consumptions->sum('total_cents');
            $net = $commission + $bonus - $advance - $consumption;
            $problem = $this->problem($entries->isEmpty(), $bonus, $consumption, $net);
            if ($problem !== null) {
                throw new BusinessRuleException($entries->isEmpty() && $bonus === 0 ? 'nothing_to_pay' : 'invalid_total', $problem, 422);
            }
            $from = $entries->min('business_date')?->toDateString() ?? $until;
            if ($paidOn < $from) {
                throw new BusinessRuleException('invalid_paid_on', 'A data do pagamento não pode ser anterior ao período.', 422, ['paid_on' => ['Antes do período.']]);
            }

            // Número sequencial da barbearia, sem buracos por corrida (trava por barbearia nesta transação).
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['commission_payout:'.$this->context->organizationId()]);
            $number = (int) CommissionPayout::query()->max('number') + 1;
            $issuedAt = CarbonImmutable::now();

            $payout = new CommissionPayout([
                'unit_id' => $unit->id, 'professional_id' => $professional->id, 'number' => $number,
                'period_from' => $from, 'period_to' => $until,
                'commission_cents' => $commission, 'bonus_cents' => $bonus, 'advance_cents' => $advance, 'consumption_cents' => $consumption, 'net_cents' => $net,
                'method' => (string) $data['method'], 'paid_on' => $paidOn, 'note' => ($data['note'] ?? null) ?: null,
                'status' => CommissionPayout::PENDING, 'issued_by' => $actor->id, 'issued_at' => $issuedAt,
            ]);
            $payout->document = $this->document($payout, $unit, $professional, $entries, $consumptions, $adjustments, $actor, $issuedAt);
            $payout->document_hash = PayoutDocument::hash($payout->document);
            $payout->save();
            CommissionEntry::query()->whereKey($entries->modelKeys())->update(['payout_id' => $payout->id]);
            ProfessionalConsumption::query()->whereKey($consumptions->modelKeys())->update(['payout_id' => $payout->id, 'status' => ProfessionalConsumption::SETTLED]); // K9
            ProfessionalAdjustment::query()->whereKey($adjustments->modelKeys())->update(['payout_id' => $payout->id, 'status' => ProfessionalConsumption::SETTLED]);
            app(LedgerPostings::class)->payout($payout); // 1.24b: saída do líquido; consumo acertado vira receita própria
            $this->audit->record('commission_payout.created', $payout, null, [
                'number' => $payout->code(), 'professional' => $professional->display_name, 'net' => Money::format($net),
                'consumption' => $consumption > 0 ? Money::format($consumption) : null,
                'method' => CommissionPayout::METHODS[$payout->method],
            ], $unit->id);

            return $payout;
        });
    }

    public function cancel(CommissionPayout $payout, string $reason, User $actor): CommissionPayout
    {
        return DB::transaction(function () use ($payout, $reason, $actor) {
            $locked = CommissionPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === CommissionPayout::SIGNED) {
                throw new BusinessRuleException('payout_signed', 'Recibo assinado não é cancelado. Para corrigir, faça outro acerto com ajuste.', 409);
            }
            if ($locked->status === CommissionPayout::CANCELLED) {
                throw new BusinessRuleException('invalid_status', 'Este recibo já está cancelado.', 409);
            }
            $before = CommissionPayout::statusLabel($locked->status);
            $locked->forceFill(['status' => CommissionPayout::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => $reason])->save();
            CommissionEntry::query()->where('payout_id', $locked->id)->update(['payout_id' => null]);
            ProfessionalConsumption::query()->where('payout_id', $locked->id)->update(['payout_id' => null, 'status' => ProfessionalConsumption::OPEN]);
            ProfessionalAdjustment::query()->where('payout_id', $locked->id)->update(['payout_id' => null, 'status' => ProfessionalConsumption::OPEN]);
            app(LedgerPostings::class)->payoutCancelled($locked, $reason);
            $this->audit->record('commission_payout.cancelled', $locked, ['status' => $before], [
                'status' => CommissionPayout::statusLabel(CommissionPayout::CANCELLED), 'number' => $locked->code(), 'reason' => $reason,
            ], $locked->unit_id);

            return $locked;
        });
    }

    /** @return Builder<CommissionEntry> */
    private function available(Unit $unit, Professional $professional, string $until): Builder
    {
        return CommissionEntry::query()->where('unit_id', $unit->id)->where('professional_id', $professional->id)
            ->where('status', CommissionEntry::RELEASED)->whereNull('payout_id')->where('business_date', '<=', $until)
            ->orderBy('business_date')->orderBy('created_at');
    }

    /** @return Builder<ProfessionalAdjustment> */
    private function openAdjustments(Unit $unit, Professional $professional, string $until): Builder
    {
        return ProfessionalAdjustment::query()->where('unit_id', $unit->id)->where('professional_id', $professional->id)
            ->where('status', ProfessionalConsumption::OPEN)->where('occurred_on', '<=', $until)->orderBy('occurred_on')->orderBy('created_at');
    }

    /** @return Builder<ProfessionalConsumption> */
    private function openConsumption(Unit $unit, Professional $professional, string $until): Builder
    {
        return ProfessionalConsumption::query()->where('unit_id', $unit->id)->where('professional_id', $professional->id)->where('charged', true) // R4
            ->where('status', ProfessionalConsumption::OPEN)->where('business_date', '<=', $until)->orderBy('consumed_at');
    }

    private function problem(bool $noEntries, int $bonus, int $consumption, int $net): ?string
    {
        return match (true) {
            $noEntries && $bonus === 0 => 'Não há comissão liberada para acertar até esta data.',
            $net <= 0 && $consumption > 0 => 'O consumo ('.Money::format($consumption).') passa da comissão: o líquido ficou em '.Money::format($net).'.',
            $net <= 0 => 'O valor líquido ficou em '.Money::format($net).'. Ele precisa ser maior que zero.',
            default => null,
        };
    }

    private function assertUntil(Unit $unit, string $until): void
    {
        if ($until > $this->today($unit)) {
            throw new BusinessRuleException('invalid_until', 'A data final não pode ser futura.', 422, ['until' => ['Data futura.']]);
        }
    }

    private function today(Unit $unit): string
    {
        return CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
    }

    /**
     * @param  Collection<int, CommissionEntry>  $entries
     * @param  Collection<int, ProfessionalConsumption>  $consumptions
     * @param  Collection<int, ProfessionalAdjustment>  $adjustments
     * @return array<string, mixed>
     */
    private function document(CommissionPayout $p, Unit $unit, Professional $professional, Collection $entries, Collection $consumptions, Collection $adjustments, User $actor, CarbonImmutable $issuedAt): array
    {
        // Quantidade de cada serviço: a do item da comanda; estorno subtrai (K12).
        $quantities = TabItem::query()->whereKey($entries->pluck('tab_item_id')->unique()->values()->all())->pluck('quantity', 'id');
        $qty = fn (CommissionEntry $e) => (int) ($quantities[$e->tab_item_id] ?? 1) * ($e->reversal_of === null ? 1 : -1);
        $serviceRows = $entries->groupBy('item_name')->map(fn ($rows, $name) => [
            'name' => (string) $name, 'quantity' => (int) $rows->sum($qty),
            'base' => Money::format((int) $rows->sum('base_cents')), 'commission' => Money::format((int) $rows->sum('amount_cents')),
        ])->sortBy('name')->values()->all();
        $tz = $unit->timezone;
        $productRows = $consumptions->groupBy('product_name')->map(fn ($rows, $name) => [
            'name' => (string) $name, 'quantity' => (int) $rows->sum('quantity'), 'total' => Money::format((int) $rows->sum('total_cents')),
        ])->sortBy('name')->values()->all();
        $org = $this->context->organization();
        $br = fn ($d) => CarbonImmutable::parse((string) $d)->format('d/m/Y');
        $days = $entries->groupBy(fn (CommissionEntry $e) => $e->business_date->toDateString())->map(fn ($rows, $date) => [
            'date' => $br($date), 'services' => $rows->count(),
            'base' => Money::format((int) $rows->sum('base_cents')), 'commission' => Money::format((int) $rows->sum('amount_cents')),
        ])->values()->all();
        $fullName = $professional->membership?->user->name;

        return [
            'version' => PayoutDocument::VERSION,
            'code' => $p->code(),
            'organization' => ['name' => $org->publicName(), 'legal_name' => $org->name],
            'unit' => ['name' => $unit->name, 'address' => trim(implode(' · ', array_filter([$unit->address_line, $unit->city, $unit->state])))],
            'professional' => ['name' => $professional->display_name, 'full_name' => $fullName],
            'period' => ['from' => $br($p->period_from), 'to' => $br($p->period_to)],
            'services' => $entries->count(),
            // 1.24c: nome do valor conforme o vínculo (cota-parte, repasse, comissão); recibos antigos não têm a chave
            'share_label' => (ContractKind::tryFrom((string) $entries->sortByDesc('business_date')->first()?->contract_kind) ?? ContractKind::Employee)->shareLabel(),
            'base' => Money::format((int) $entries->sum('base_cents')),
            'days' => $days,
            'service_items' => $serviceRows,
            'service_quantity' => array_sum(array_column($serviceRows, 'quantity')),
            'consumption_items' => $productRows,
            'consumption_quantity' => (int) $consumptions->sum('quantity'),
            'consumptions' => $consumptions->map(fn (ProfessionalConsumption $c) => [
                'at' => CarbonImmutable::instance($c->consumed_at)->setTimezone($tz)->format('d/m/Y H:i'), 'product' => $c->product_name,
                'quantity' => $c->quantity, 'unit_price' => Money::format($c->unit_price_cents), 'total' => Money::format($c->total_cents),
            ])->values()->all(),
            'lines' => $adjustments->map(fn (ProfessionalAdjustment $a) => [
                'kind' => $a->kindLabel(), 'date' => $a->occurred_on->format('d/m/Y'), 'description' => $a->description,
                'method' => $a->method ? CommissionPayout::METHODS[$a->method] : null,
                'amount' => ($a->kind === ProfessionalAdjustment::BONUS ? '+ ' : '− ').Money::format($a->amount_cents),
            ])->values()->all(),
            'totals' => [
                'commission' => Money::format($p->commission_cents), 'bonus' => Money::format($p->bonus_cents),
                'advance' => Money::format($p->advance_cents), 'consumption' => Money::format($p->consumption_cents),
                'net' => Money::format($p->net_cents), 'net_cents' => $p->net_cents,
            ],
            'payment' => ['method' => CommissionPayout::METHODS[$p->method], 'paid_on' => $br($p->paid_on), 'note' => $p->note],
            'issued' => ['by' => $actor->name, 'at' => $issuedAt->setTimezone($unit->timezone)->format('d/m/Y H:i')],
            'declaration' => PayoutDocument::declaration($p->net_cents),
            'legal' => PayoutDocument::LEGAL,
        ];
    }
}
