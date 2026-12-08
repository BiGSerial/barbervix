<?php

namespace App\Actions\Commission;

use App\Audit\AuditLogger;
use App\Domain\Commission\PayoutDocument;
use App\Exceptions\BusinessRuleException;
use App\Models\CommissionEntry;
use App\Models\CommissionPayout;
use App\Models\CommissionPayoutLine;
use App\Models\Professional;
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

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public function preview(Unit $unit, Professional $professional, string $until, array $lines = []): array
    {
        $this->assertUntil($unit, $until);
        $entries = $this->available($unit, $professional, $until)->get(['business_date', 'amount_cents']);
        $expected = (int) CommissionEntry::query()->where('unit_id', $unit->id)->where('professional_id', $professional->id)
            ->where('status', CommissionEntry::EXPECTED)->whereNull('payout_id')->where('business_date', '<=', $until)->sum('amount_cents');
        $total = (int) $entries->sum('amount_cents');
        $bonus = array_sum(array_map(fn ($l) => ($l['kind'] ?? '') === 'bonus' ? (int) ($l['amount_cents'] ?? 0) : 0, $lines));
        $advance = array_sum(array_map(fn ($l) => ($l['kind'] ?? '') === 'advance' ? (int) ($l['amount_cents'] ?? 0) : 0, $lines));
        $net = $total + $bonus - $advance;
        $problem = match (true) {
            $entries->isEmpty() && $bonus === 0 => 'Não há comissão liberada para acertar até esta data.',
            $net <= 0 => 'O valor líquido precisa ser maior que zero.',
            default => null,
        };

        return [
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
        /** @var list<array{kind: string, description: string, amount_cents: int}> $lines */
        $lines = array_map(fn (array $l) => [
            'kind' => (string) $l['kind'], 'description' => trim((string) preg_replace('/\s+/u', ' ', (string) $l['description'])), 'amount_cents' => (int) $l['amount_cents'],
        ], array_values((array) ($data['lines'] ?? [])));

        return DB::transaction(function () use ($unit, $professional, $data, $actor, $until, $paidOn, $lines) {
            /** @var Collection<int, CommissionEntry> $entries */
            $entries = $this->available($unit, $professional, $until)->lockForUpdate()->get();
            if (isset($data['expected_count']) && (int) $data['expected_count'] !== $entries->count()) {
                throw new BusinessRuleException('entries_changed', 'Os lançamentos mudaram desde a prévia. Confira de novo.', 409);
            }
            $commission = (int) $entries->sum('amount_cents');
            $bonus = array_sum(array_map(fn ($l) => $l['kind'] === 'bonus' ? $l['amount_cents'] : 0, $lines));
            $advance = array_sum(array_map(fn ($l) => $l['kind'] === 'advance' ? $l['amount_cents'] : 0, $lines));
            if ($entries->isEmpty() && $bonus === 0) {
                throw new BusinessRuleException('nothing_to_pay', 'Não há comissão liberada para acertar até esta data.', 422);
            }
            $net = $commission + $bonus - $advance;
            if ($net <= 0) {
                throw new BusinessRuleException('invalid_total', 'O valor líquido ficou em '.Money::format($net).'. Ele precisa ser maior que zero.', 422);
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
                'commission_cents' => $commission, 'bonus_cents' => $bonus, 'advance_cents' => $advance, 'net_cents' => $net,
                'method' => (string) $data['method'], 'paid_on' => $paidOn, 'note' => ($data['note'] ?? null) ?: null,
                'status' => CommissionPayout::PENDING, 'issued_by' => $actor->id, 'issued_at' => $issuedAt,
            ]);
            $payout->document = $this->document($payout, $unit, $professional, $entries, $lines, $actor, $issuedAt);
            $payout->document_hash = PayoutDocument::hash($payout->document);
            $payout->save();
            foreach ($lines as $line) {
                CommissionPayoutLine::create(['payout_id' => $payout->id] + $line);
            }
            CommissionEntry::query()->whereKey($entries->modelKeys())->update(['payout_id' => $payout->id]);
            $this->audit->record('commission_payout.created', $payout, null, [
                'number' => $payout->code(), 'professional' => $professional->display_name, 'net' => Money::format($net),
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
     * @param  list<array{kind: string, description: string, amount_cents: int}>  $lines
     * @return array<string, mixed>
     */
    private function document(CommissionPayout $p, Unit $unit, Professional $professional, Collection $entries, array $lines, User $actor, CarbonImmutable $issuedAt): array
    {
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
            'base' => Money::format((int) $entries->sum('base_cents')),
            'days' => $days,
            'lines' => array_map(fn ($l) => [
                'kind' => $l['kind'] === 'bonus' ? 'Bônus' : 'Vale/adiantamento', 'description' => $l['description'],
                'amount' => ($l['kind'] === 'bonus' ? '+ ' : '− ').Money::format($l['amount_cents']),
            ], $lines),
            'totals' => [
                'commission' => Money::format($p->commission_cents), 'bonus' => Money::format($p->bonus_cents),
                'advance' => Money::format($p->advance_cents), 'net' => Money::format($p->net_cents), 'net_cents' => $p->net_cents,
            ],
            'payment' => ['method' => CommissionPayout::METHODS[$p->method], 'paid_on' => $br($p->paid_on), 'note' => $p->note],
            'issued' => ['by' => $actor->name, 'at' => $issuedAt->setTimezone($unit->timezone)->format('d/m/Y H:i')],
            'declaration' => PayoutDocument::declaration($p->net_cents),
            'legal' => PayoutDocument::LEGAL,
        ];
    }
}
