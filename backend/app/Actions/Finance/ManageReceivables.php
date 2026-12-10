<?php

namespace App\Actions\Finance;

use App\Actions\Cash\ManageCash;
use App\Audit\AuditLogger;
use App\Domain\Finance\FinanceCategory;
use App\Domain\Ledger\FinancialAccounts;
use App\Domain\Ledger\LedgerPostings;
use App\Domain\Receivables\ReceivableBook;
use App\Exceptions\BusinessRuleException;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Receivable;
use App\Models\Tab;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Contas a receber (1.24): entradas avulsas (com parcelas), confirmação de recebimento (total,
 * parcial, com juros ou desconto), desfazer e cancelar, e o fiado recebido no caixa (F26).
 * Registro de recebimentos feitos fora do BarberVix: nada aqui cobra ou recebe dinheiro (ADR-0006).
 */
final class ManageReceivables
{
    public const MAX_INSTALLMENTS = 24;

    public const MAX_RECEIVED_DAYS_BACK = 366;

    public function __construct(private readonly AuditLogger $audit, private readonly LedgerPostings $ledger) {}

    /**
     * @param  array<string, mixed>  $data  category, description, amount_cents (total), competence (Y-m), expected_on, installments?, counterparty_id?, financial_account_id?, note?
     * @return list<Receivable>
     */
    public function create(Unit $unit, array $data, User $actor): array
    {
        $category = FinanceCategory::from((string) $data['category']);
        if ($category->direction() !== 'in') {
            throw new BusinessRuleException('invalid_category', 'Escolha uma categoria de receita.', 422, ['category' => ['Categoria inválida.']]);
        }
        $total = (int) $data['amount_cents'];
        $n = max(1, min(self::MAX_INSTALLMENTS, (int) ($data['installments'] ?? 1)));
        if ($total < $n) {
            throw new BusinessRuleException('invalid_installments', 'Valor pequeno demais para essa quantidade de parcelas.', 422, ['installments' => ['Parcelas demais.']]);
        }
        $base = intdiv($total, $n);
        $first = CarbonImmutable::parse((string) $data['expected_on']);
        $competence = CarbonImmutable::parse($data['competence'].'-01');
        $group = $n > 1 ? (string) Str::uuid7() : null;
        $description = trim((string) preg_replace('/\s+/u', ' ', (string) $data['description']));

        return DB::transaction(function () use ($unit, $data, $actor, $category, $total, $n, $base, $first, $competence, $group, $description) {
            $out = [];
            for ($i = 1; $i <= $n; $i++) {
                $amount = $i === $n ? $total - $base * ($n - 1) : $base; // resto do arredondamento na última
                $r = Receivable::create([
                    'unit_id' => $unit->id, 'source' => 'manual', 'category' => $category->value, 'status' => Receivable::PENDING,
                    'description' => $n > 1 ? mb_substr("{$description} ({$i}/{$n})", 0, 120) : $description,
                    'gross_cents' => $amount, 'fee_cents' => 0, 'net_cents' => $amount,
                    // parcela: competência da venda é a mesma (a receita é reconhecida uma vez, no mês do fato)
                    'competence' => $competence->toDateString(), 'expected_on' => $first->addMonthsNoOverflow($i - 1)->toDateString(),
                    'counterparty_id' => $data['counterparty_id'] ?? null, 'financial_account_id' => $data['financial_account_id'] ?? null,
                    'group_id' => $group, 'installment' => $n > 1 ? $i : null, 'installments' => $n > 1 ? $n : null,
                    'note' => $data['note'] ?? null, 'created_by' => $actor->id,
                ]);
                $this->ledger->receivableRevenue($r);
                $out[] = $r;
            }
            $this->audit->record('receivable.created', $out[0], null, [
                'category' => $category->label(), 'description' => $description, 'amount' => Money::format($total), 'installments' => (string) $n,
            ], $unit->id);

            return $out;
        });
    }

    /**
     * Confirma o recebimento (F23). Valor diferente do líquido: juros/multa (a mais) ou desconto
     * (a menos); com `partial`, o que falta vira um novo a receber com o mesmo vencimento.
     *
     * @param  array{received_on: string, received_cents?: int|null, partial?: bool, financial_account_id?: string|null, note?: string|null}  $data
     */
    public function receive(Receivable $receivable, array $data, User $actor): Receivable
    {
        $unit = $receivable->unit;
        $this->assertReceivedOn($unit, $data['received_on']);

        return DB::transaction(function () use ($receivable, $data, $actor) {
            $locked = $this->lockPending($receivable);
            $amount = isset($data['received_cents']) ? (int) $data['received_cents'] : $locked->net_cents;
            $partial = (bool) ($data['partial'] ?? false);
            if ($locked->net_cents > 0 && ($amount <= 0 || ($partial && $amount >= $locked->net_cents))) {
                throw new BusinessRuleException('invalid_amount', $partial ? 'No recebimento parcial, informe menos que o total.' : 'Informe o valor recebido.', 422, ['received_cents' => ['Valor inválido.']]);
            }
            if ($locked->net_cents < 0) {
                $amount = $locked->net_cents; // estorno a descontar: sai o valor estornado
                $partial = false;
            }
            $locked->forceFill([
                'status' => Receivable::RECEIVED, 'received_on' => $data['received_on'], 'received_cents' => $amount, 'received_by' => $actor->id,
                'financial_account_id' => $data['financial_account_id'] ?? $locked->financial_account_id,
                'note' => isset($data['note']) ? mb_substr((string) $data['note'], 0, 200) : $locked->note,
            ])->save();
            $n = $this->receiptCount($locked);
            $this->ledger->receivableReceived($locked, $n, $partial);
            if ($partial) {
                $rest = $locked->replicate(['status', 'received_on', 'received_cents', 'received_by', 'received_payment_id', 'payment_id', 'note']);
                $rest->forceFill([
                    'organization_id' => $locked->organization_id, 'status' => Receivable::PENDING, 'parent_id' => $locked->id,
                    'description' => mb_substr('Saldo · '.$locked->description, 0, 120),
                    'gross_cents' => $locked->net_cents - $amount, 'fee_cents' => 0, 'net_cents' => $locked->net_cents - $amount, 'fee_bp' => 0,
                    'created_by' => $actor->id,
                ])->save();
            }
            $this->audit->record('receivable.received', $locked, ['status' => 'Pendente'], [
                'status' => 'Recebido', 'amount' => Money::format($amount), 'on' => CarbonImmutable::parse($data['received_on'])->format('d/m/Y'),
                'partial' => $partial ? 'sim' : null,
            ], $locked->unit_id);

            return $locked;
        });
    }

    /**
     * Vários de uma vez (F23: conferência do extrato da maquininha), todos pelo líquido na mesma data.
     *
     * @param  list<string>  $ids
     */
    public function receiveMany(array $ids, string $receivedOn, User $actor): int
    {
        return DB::transaction(function () use ($ids, $receivedOn, $actor) {
            $count = 0;
            foreach (Receivable::query()->whereKey($ids)->with('unit')->orderBy('expected_on')->get() as $r) {
                $this->receive($r, ['received_on' => $receivedOn], $actor);
                $count++;
            }

            return $count;
        });
    }

    public function unreceive(Receivable $receivable, string $reason): Receivable
    {
        return DB::transaction(function () use ($receivable, $reason) {
            $locked = Receivable::query()->whereKey($receivable->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== Receivable::RECEIVED) {
                throw new BusinessRuleException('receivable_not_received', 'Só o que foi recebido pode ser desfeito.', 409);
            }
            if ($locked->received_payment_id !== null) {
                throw new BusinessRuleException('received_at_cash', 'Recebido no caixa: corrija pelo estorno da comanda ou pela conferência do caixa.', 409);
            }
            $child = Receivable::query()->where('parent_id', $locked->id)->lockForUpdate()->first();
            if ($child !== null && $child->status !== Receivable::PENDING) {
                throw new BusinessRuleException('receivable_has_settled_rest', 'O saldo deste recebimento já foi tratado. Desfaça o saldo antes.', 409);
            }
            $child?->delete(); // o saldo nasceu deste recebimento e ainda está pendente: some com ele
            $this->ledger->receivableUnreceived($locked, $reason);
            $locked->forceFill(['status' => Receivable::PENDING, 'received_on' => null, 'received_cents' => null, 'received_by' => null])->save();
            $this->audit->record('receivable.unreceived', $locked, ['status' => 'Recebido'], ['status' => 'Pendente', 'reason' => $reason], $locked->unit_id);

            return $locked;
        });
    }

    /** Cancelar: avulsa estorna a receita; fiado vira perda; cartão só pelo estorno da comanda. */
    public function cancel(Receivable $receivable, string $reason): Receivable
    {
        return DB::transaction(function () use ($receivable, $reason) {
            $locked = $this->lockPending($receivable);
            if ($locked->source === 'card' || $locked->reversal_of !== null) {
                throw new BusinessRuleException('cancel_via_tab', 'Cartão a cair e estorno a descontar mudam pelo estorno da comanda.', 409);
            }
            $locked->forceFill(['status' => Receivable::CANCELLED, 'cancel_reason' => $reason])->save();
            $this->ledger->receivableCancelled($locked, writeOff: true);
            $this->audit->record('receivable.cancelled', $locked, ['status' => 'Pendente'], ['status' => 'Cancelado', 'reason' => $reason, 'amount' => Money::format($locked->net_cents)], $locked->unit_id);

            return $locked;
        });
    }

    /**
     * F26: fiado recebido no balcão. Registra a linha no caixa aberto (entra no esperado daquela forma);
     * se for cartão com prazo/taxa, nasce o cartão a cair. Recebimento do valor total.
     */
    public function receiveAtCash(Receivable $receivable, PaymentMethod $method, string $requestId, ManageCash $cash): Receivable
    {
        if ($receivable->source !== 'account' || $receivable->net_cents <= 0) {
            throw new BusinessRuleException('not_account', 'Só fiado é recebido no caixa.', 409);
        }
        if ($method->kind === 'account' || ! $method->active || $method->unit_id !== $receivable->unit_id) {
            throw new BusinessRuleException('invalid_payment', 'Escolha uma forma de pagamento ativa desta unidade.', 422, ['method_id' => ['Forma inválida.']]);
        }
        $existing = Payment::query()->where('request_id', $requestId)->where('kind', 'receipt')->first();
        if ($existing !== null) {
            return $receivable->refresh();
        }

        return DB::transaction(function () use ($receivable, $method, $requestId, $cash) {
            $locked = $this->lockPending($receivable);
            $unit = $locked->unit;
            $session = $cash->currentSession($unit);
            $tab = Tab::query()->whereKey($locked->tab_id)->firstOrFail();
            $payment = Payment::create([
                'unit_id' => $unit->id, 'cash_session_id' => $session->id, 'tab_id' => $tab->id,
                'payment_method_id' => $method->id, 'method_name' => $method->name, 'method_kind' => $method->kind,
                'kind' => 'receipt', 'amount_cents' => $locked->net_cents, 'received_cents' => $method->kind === 'cash' ? $locked->net_cents : null,
                'change_cents' => 0, 'request_id' => $requestId, 'reason' => 'Recebimento de fiado', 'created_by' => auth()->id(), 'created_at' => now(),
            ]);
            $today = CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
            $locked->forceFill(['status' => Receivable::RECEIVED, 'received_on' => $today, 'received_cents' => $locked->net_cents,
                'received_payment_id' => $payment->id, 'received_by' => auth()->id()])->save();
            $card = app(ReceivableBook::class)->fromPayment($payment, $tab, $unit, $method);
            if ($card === null) {
                $this->ledger->receivableReceived($locked, 1, false, FinancialAccounts::forMethod($unit, $method, $method->kind));
            }
            $this->audit->record('receivable.received_at_cash', $locked, ['status' => 'Pendente'], [
                'status' => 'Recebido', 'amount' => Money::format($locked->net_cents), 'method' => $method->name,
            ], $unit->id);

            return $locked;
        });
    }

    private function lockPending(Receivable $receivable): Receivable
    {
        $locked = Receivable::query()->with('unit')->whereKey($receivable->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== Receivable::PENDING) {
            throw new BusinessRuleException('receivable_not_pending', 'Este a receber não está pendente.', 409);
        }

        return $locked;
    }

    private function receiptCount(Receivable $r): int
    {
        return (int) DB::table('ledger_entries')->where('origin_type', 'receivable')->where('origin_id', $r->id)
            ->where('event_key', 'like', "receivable:{$r->id}:receipt:%")->whereNull('reversal_of')->count() + 1;
    }

    private function assertReceivedOn(Unit $unit, string $date): void
    {
        $today = CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
        if ($date > $today || $date < CarbonImmutable::parse($today)->subDays(self::MAX_RECEIVED_DAYS_BACK)->toDateString()) {
            throw new BusinessRuleException('invalid_date', 'A data do recebimento vai de um ano atrás até hoje.', 422, ['received_on' => ['Data fora do permitido.']]);
        }
    }
}
