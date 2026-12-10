<?php

namespace App\Actions\Finance;

use App\Actions\Cash\ManageCash;
use App\Audit\AuditLogger;
use App\Domain\Finance\FinanceCategory;
use App\Domain\Ledger\LedgerPostings;
use App\Exceptions\BusinessRuleException;
use App\Models\Bill;
use App\Models\Professional;
use App\Models\ProfessionalAdjustment;
use App\Models\ProfessionalConsumption;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Contas a pagar (financeiro 1.23, F12–F17). Permissão checada no controller (FinanceAccess). */
final class ManageBills
{
    public const MAX_PAID_DAYS_BACK = 60;

    public function __construct(private readonly AuditLogger $audit, private readonly ManageCash $cash, private readonly LedgerPostings $ledger) {}

    /** @param  array<string, mixed>  $data */
    public function create(Unit $unit, array $data, User $actor): Bill
    {
        return DB::transaction(function () use ($unit, $data, $actor) {
            $bill = Bill::create([
                'unit_id' => $unit->id, 'category' => (string) $data['category'], 'description' => self::clean((string) $data['description']),
                'amount_cents' => (int) $data['amount_cents'], 'competence' => self::month((string) $data['competence']),
                'due_on' => (string) $data['due_on'], 'note' => isset($data['note']) ? self::clean((string) $data['note']) : null,
                'status' => Bill::OPEN, 'created_by' => $actor->id,
            ] + self::classification($data));
            $this->audit->record('bill.created', $bill, null, self::auditView($bill), $unit->id);
            $this->ledger->billAccrued($bill->setRelation('unit', $unit)); // 1.24b: despesa na competência

            return $bill;
        });
    }

    /**
     * F11: só conta em aberto muda (a luz varia todo mês).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Bill $bill, array $data): Bill
    {
        return DB::transaction(function () use ($bill, $data) {
            $locked = $this->lockOpen($bill);
            $before = self::auditView($locked);
            $locked->fill(array_filter([
                'category' => $locked->membership_id === null && isset($data['category']) ? (string) $data['category'] : null,
                'description' => isset($data['description']) ? self::clean((string) $data['description']) : null,
                'amount_cents' => isset($data['amount_cents']) ? (int) $data['amount_cents'] : null,
                'competence' => isset($data['competence']) ? self::month((string) $data['competence']) : null,
                'due_on' => $data['due_on'] ?? null,
            ], fn ($v) => $v !== null));
            if (array_key_exists('note', $data)) {
                $locked->note = $data['note'] === null ? null : self::clean((string) $data['note']);
            }
            $locked->fill(self::classification($data));
            $locked->save();
            $this->audit->record('bill.updated', $locked, $before, self::auditView($locked), $locked->unit_id);
            if ($locked->wasChanged(['amount_cents', 'competence', 'category'])) {
                $this->ledger->billAccrued($locked); // estorna a despesa anterior e lança a nova
            }

            return $locked;
        });
    }

    /**
     * Dar baixa (F12–F16).
     *
     * @param  array{paid_on: string, method: string, paid_cents?: int|null, note?: string|null, adjustment_ids?: list<string>, consumption_ids?: list<string>, financial_account_id?: string|null}  $data
     */
    public function pay(Bill $bill, array $data, User $actor): Bill
    {
        $today = CarbonImmutable::now()->setTimezone($bill->loadMissing('unit')->unit->timezone)->startOfDay();
        $paidOn = (string) $data['paid_on'];
        if ($paidOn > $today->toDateString() || $paidOn < $today->subDays(self::MAX_PAID_DAYS_BACK)->toDateString()) {
            throw new BusinessRuleException('paid_on_out_of_range', 'A data do pagamento precisa ser de hoje até '.self::MAX_PAID_DAYS_BACK.' dias atrás.', 422, ['paid_on' => ['Data fora do permitido.']]);
        }

        return DB::transaction(function () use ($bill, $data, $actor, $paidOn) {
            $locked = $this->lockOpen($bill);
            [$adjustments, $consumptions] = $this->deductions($locked, $data['adjustment_ids'] ?? [], $data['consumption_ids'] ?? []);
            $deductions = (int) $adjustments->sum('amount_cents') + (int) $consumptions->sum('total_cents');
            if ($deductions > $locked->amount_cents) {
                throw new BusinessRuleException('deductions_exceed_salary', 'Os descontos passam do salário ('.Money::format($locked->amount_cents).'). Desconte menos e deixe o resto para o próximo acerto.', 422);
            }
            $paid = isset($data['paid_cents']) ? (int) $data['paid_cents'] : $locked->amount_cents - $deductions;

            $movementId = null;
            if ($data['method'] === 'cash_drawer' && $paid > 0) { // F13
                $session = ManageCash::openSession($locked->unit)
                    ?? throw new BusinessRuleException('cash_closed', 'Abra o caixa da unidade para pagar com o dinheiro da gaveta.', 409);
                $movementId = $this->cash->movement($session, 'withdrawal', $paid, mb_substr('Conta: '.$locked->description, 0, 200), ledger: false)->id;
            }
            $locked->forceFill([
                'status' => Bill::PAID, 'paid_on' => $paidOn, 'paid_cents' => $paid, 'deductions_cents' => $deductions,
                'paid_method' => (string) $data['method'], 'paid_note' => isset($data['note']) ? self::clean((string) $data['note']) : null,
                'cash_movement_id' => $movementId, 'paid_by' => $actor->id,
                'financial_account_id' => $data['method'] === 'cash_drawer' ? null : ($data['financial_account_id'] ?? $locked->financial_account_id),
            ])->save();
            ProfessionalAdjustment::query()->whereKey($adjustments->modelKeys())->update(['bill_id' => $locked->id, 'status' => ProfessionalConsumption::SETTLED]);
            ProfessionalConsumption::query()->whereKey($consumptions->modelKeys())->update(['bill_id' => $locked->id, 'status' => ProfessionalConsumption::SETTLED]);
            $this->ledger->billPaid($locked, $consumptions); // 1.24b: saída de caixa, juros/desconto, consumo descontado
            $this->audit->record('bill.paid', $locked, ['status' => 'Em aberto'], ['status' => 'Paga'] + self::auditView($locked) + array_filter([
                'paid_on' => CarbonImmutable::parse($paidOn)->format('d/m/Y'), 'method' => Bill::METHODS[(string) $data['method']],
                'paid' => $locked->membership_id === null ? Money::format($paid) : null,
                'deductions' => $adjustments->count() + $consumptions->count() > 0 ? ($adjustments->count() + $consumptions->count()).' desconto(s)' : null,
            ]), $locked->unit_id);

            return $locked;
        });
    }

    /** F14: volta para Em aberto e devolve os descontos. A sangria fica (o caixa registra a volta com reforço). */
    public function unpay(Bill $bill, string $reason): Bill
    {
        return DB::transaction(function () use ($bill, $reason) {
            /** @var Bill $locked */
            $locked = Bill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== Bill::PAID) {
                throw new BusinessRuleException('bill_not_paid', 'Esta conta não está paga.', 409);
            }
            ProfessionalAdjustment::query()->where('bill_id', $locked->id)->update(['bill_id' => null, 'status' => ProfessionalConsumption::OPEN]);
            ProfessionalConsumption::query()->where('bill_id', $locked->id)->update(['bill_id' => null, 'status' => ProfessionalConsumption::OPEN]);
            $locked->forceFill([
                'status' => Bill::OPEN, 'paid_on' => null, 'paid_cents' => null, 'deductions_cents' => 0, 'paid_method' => null,
                'paid_note' => null, 'cash_movement_id' => null, 'paid_by' => null,
            ])->save();
            $this->ledger->billUnpaid($locked, $reason);
            $this->audit->record('bill.unpaid', $locked, ['status' => 'Paga'], ['status' => 'Em aberto', 'reason' => $reason] + self::auditView($locked), $locked->unit_id);

            return $locked;
        });
    }

    public function cancel(Bill $bill, string $reason, User $actor): Bill
    {
        return DB::transaction(function () use ($bill, $reason, $actor) {
            $locked = $this->lockOpen($bill);
            $locked->forceFill(['status' => Bill::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => $reason])->save();
            $this->ledger->billAccrualReversed($locked, 'Conta cancelada');
            $this->audit->record('bill.cancelled', $locked, ['status' => 'Em aberto'], ['status' => 'Cancelada', 'reason' => $reason] + self::auditView($locked), $locked->unit_id);

            return $locked;
        });
    }

    /** Profissional ligado ao salário (F16), ou null. */
    public static function professionalOf(Bill $bill): ?Professional
    {
        return $bill->membership_id === null ? null : Professional::query()->where('membership_id', $bill->membership_id)->first();
    }

    /**
     * Vales e consumo em aberto que podem ser descontados neste salário (F16).
     *
     * @return array{0: Collection<int, ProfessionalAdjustment>, 1: Collection<int, ProfessionalConsumption>}
     */
    public static function candidates(Bill $bill): array
    {
        $professional = self::professionalOf($bill);
        if ($professional === null) {
            return [new Collection, new Collection];
        }
        $until = CarbonImmutable::instance($bill->competence)->endOfMonth()->toDateString();

        return [
            ProfessionalAdjustment::query()->where('professional_id', $professional->id)->where('unit_id', $bill->unit_id)
                ->where('kind', ProfessionalAdjustment::ADVANCE)->where('status', ProfessionalConsumption::OPEN)
                ->where('occurred_on', '<=', $until)->orderBy('occurred_on')->get(),
            ProfessionalConsumption::query()->where('professional_id', $professional->id)->where('unit_id', $bill->unit_id)
                ->where('charged', true)->where('status', ProfessionalConsumption::OPEN)->where('business_date', '<=', $until)->orderBy('business_date')->get(),
        ];
    }

    /**
     * @param  list<string>  $adjustmentIds
     * @param  list<string>  $consumptionIds
     * @return array{0: Collection<int, ProfessionalAdjustment>, 1: Collection<int, ProfessionalConsumption>}
     */
    private function deductions(Bill $bill, array $adjustmentIds, array $consumptionIds): array
    {
        if ($adjustmentIds === [] && $consumptionIds === []) {
            return [new Collection, new Collection];
        }
        [$adjustments, $consumptions] = self::candidates($bill);
        $adjustments = $adjustments->whereIn('id', $adjustmentIds)->values();
        $consumptions = $consumptions->whereIn('id', $consumptionIds)->values();
        if ($adjustments->count() !== count(array_unique($adjustmentIds)) || $consumptions->count() !== count(array_unique($consumptionIds))) {
            throw new BusinessRuleException('invalid_deduction', 'Algum desconto não é desta pessoa, desta unidade ou já foi acertado. Atualize a tela.', 422);
        }
        // trava as linhas para o acerto de comissão não pegar as mesmas ao mesmo tempo
        ProfessionalAdjustment::query()->whereKey($adjustments->modelKeys())->lockForUpdate()->get();
        ProfessionalConsumption::query()->whereKey($consumptions->modelKeys())->lockForUpdate()->get();

        return [$adjustments, $consumptions];
    }

    /**
     * Classificação opcional (1.24b): subconta do plano, centro de custo, fornecedor e conta de saída.
     * Os ids já foram conferidos na organização pelo controller.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private static function classification(array $data): array
    {
        return array_intersect_key(array_map(fn ($v) => $v === null ? null : (string) $v, $data),
            array_flip(['chart_account_id', 'cost_center_id', 'counterparty_id', 'financial_account_id']));
    }

    private function lockOpen(Bill $bill): Bill
    {
        /** @var Bill $locked */
        $locked = Bill::query()->with('unit')->whereKey($bill->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== Bill::OPEN) {
            throw new BusinessRuleException('bill_not_open', 'Esta conta não está em aberto.', 409);
        }

        return $locked;
    }

    /**
     * Auditoria sem o valor de salário (LGPD: dado financeiro do colaborador).
     *
     * @return array<string, string>
     */
    private static function auditView(Bill $bill): array
    {
        return array_filter([
            'description' => $bill->description,
            'category' => FinanceCategory::from($bill->category)->label(),
            'amount' => $bill->membership_id === null ? Money::format($bill->amount_cents) : null,
            'competence' => CarbonImmutable::instance($bill->competence)->format('m/Y'),
            'due_on' => CarbonImmutable::instance($bill->due_on)->format('d/m/Y'),
        ]);
    }

    public static function month(string $yearMonth): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', substr($yearMonth, 0, 7))->startOfMonth()->toDateString();
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
