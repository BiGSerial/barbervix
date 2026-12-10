<?php

namespace App\Domain\Ledger;

use App\Domain\Finance\FinanceCategory;
use App\Domain\Tabs\TabTotals;
use App\Models\Bill;
use App\Models\CashMovement;
use App\Models\CommissionEntry;
use App\Models\CommissionPayout;
use App\Models\Counterparty;
use App\Models\LedgerEntry;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\ProfessionalAdjustment;
use App\Models\ProfessionalConsumption;
use App\Models\Receivable;
use App\Models\StockMovement;
use App\Models\Tab;
use App\Models\TabItem;
use App\Models\Unit;
use App\Support\Allocation;
use Carbon\CarbonImmutable;

/**
 * Tradução de cada fato operacional em lançamentos (1.24b, ADR-0010). Chaves de evento estáveis:
 * repetir a mesma operação (ou reconstruir o histórico) não duplica nada.
 *
 * Comanda paga:  receita de serviços e de produtos (competência = dia do atendimento), custo do que
 *                foi vendido e material da ficha técnica gravados na venda; recebimento por forma
 *                (só caixa). Cartão com prazo/taxa e fiado viram recebível (1.24) e não entram no caixa.
 * Estorno:       lançamentos opostos no dia do estorno.
 * Comissão:      custo (ou cota-parte, conforme o vínculo, 1.24c) na competência do atendimento.
 * Conta a pagar: despesa na competência ao lançar; saída de caixa ao pagar; juros/desconto à parte.
 */
final class LedgerPostings
{
    public function __construct(private readonly FinancialRecorder $recorder) {}

    // ───────────── Comanda ─────────────

    /** @param  iterable<Payment>  $payments  linhas criadas neste pagamento */
    public function tabPaid(Tab $tab, string $requestId, iterable $payments): void
    {
        $tab->loadMissing(['items', 'unit']);
        $unit = $tab->unit;
        $date = $tab->business_date->toDateString();
        $counterparty = $this->revenueCounterparty($tab);
        $totals = TabTotals::of($tab);
        $services = $products = 0;
        $weights = [];
        foreach ($tab->items as $item) {
            $net = $totals->finalByItem[$item->id] ?? 0;
            $item->kind === TabItem::PRODUCT ? $products += $net : $services += $net;
            $weights[$item->kind] = ($weights[$item->kind] ?? 0) + $net;
        }
        // acréscimo acompanha a receita proporcionalmente (serviços e produtos)
        if ($totals->surcharge > 0) {
            $split = Allocation::largestRemainder($totals->surcharge, ['service' => max(0, $services), 'product' => max(0, $products)] + (($services + $products) === 0 ? ['service' => 1] : []));
            $services += $split['service'] ?? 0;
            $products += $split['product'] ?? 0;
        }
        $base = ['occurred_on' => $date, 'origin_type' => 'tab', 'origin_id' => $tab->id, 'counterparty_id' => $counterparty];
        $this->recorder->post($unit, "tab:{$tab->id}:{$requestId}:services", LedgerNature::SaleService, $base + ['result_cents' => $services, 'description' => "Comanda #{$tab->number} · serviços"]);
        $this->recorder->post($unit, "tab:{$tab->id}:{$requestId}:products", LedgerNature::SaleProduct, $base + ['result_cents' => $products, 'description' => "Comanda #{$tab->number} · produtos"]);

        [$productCost, $supplyCost] = $this->costs($tab);
        $this->recorder->post($unit, "tab:{$tab->id}:{$requestId}:cogs", LedgerNature::CogsProduct, $base + ['result_cents' => -$productCost, 'description' => "Comanda #{$tab->number} · custo dos produtos"]);
        $this->recorder->post($unit, "tab:{$tab->id}:{$requestId}:supplies", LedgerNature::CogsSupply, $base + ['result_cents' => -$supplyCost, 'description' => "Comanda #{$tab->number} · material dos serviços"]);

        foreach ($payments as $payment) {
            $this->payment($payment, $tab, $unit, $counterparty);
        }
    }

    /** Recebimento de uma linha de pagamento: entra no caixa, salvo se virou recebível (cartão com prazo/taxa, fiado). */
    public function payment(Payment $payment, Tab $tab, Unit $unit, ?string $counterparty): void
    {
        if (app(CashDeferral::class)->deferred($payment)) {
            return;
        }
        $method = PaymentMethod::query()->find($payment->payment_method_id);
        $this->recorder->post($unit, "payment:{$payment->id}", LedgerNature::SalesReceipt, [
            'cash_cents' => $payment->amount_cents, 'occurred_on' => $this->localDate($unit, $payment->created_at),
            'origin_type' => 'payment', 'origin_id' => $payment->id, 'counterparty_id' => $counterparty,
            'financial_account_id' => FinancialAccounts::forMethod($unit, $method, $payment->method_kind),
            'description' => "Comanda #{$tab->number} · {$payment->method_name}",
        ]);
    }

    /**
     * Estorno da comanda: devolve a receita e o custo daquele pagamento e tira do caixa o que entrou.
     *
     * @param  iterable<Payment>  $reversals  linhas negativas criadas pelo estorno
     */
    public function tabRefunded(Tab $tab, string $originalRequestId, iterable $reversals, string $reason): void
    {
        $unit = $tab->unit;
        $today = CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString();
        foreach (FinancialRecorder::active('tab', $tab->id, "tab:{$tab->id}:{$originalRequestId}:") as $entry) {
            $this->recorder->reverse($entry, $entry->event_key.':reversal', "Estorno · {$entry->description} · {$reason}", $today);
        }
        foreach ($reversals as $reversal) {
            $original = LedgerEntry::query()->where('event_key', "payment:{$reversal->reversal_of}")->first();
            if ($original !== null) {
                $this->recorder->reverse($original, "payment:{$reversal->id}", "Estorno · {$original->description}", $today);
            }
            app(CashDeferral::class)->reversed($reversal, $reason);
        }
    }

    // ───────────── Comissão ─────────────

    public function commission(CommissionEntry $entry): void
    {
        if ($entry->amount_cents === 0) {
            return;
        }
        $unit = Unit::query()->findOrFail($entry->unit_id);
        [$nature, $chartKey] = app(CommissionClassifier::class)->classify($entry);
        $counterparty = Counterparty::query()->where('professional_id', $entry->professional_id)->value('id');
        $this->recorder->post($unit, "commission:{$entry->id}", $nature, [
            'result_cents' => -$entry->amount_cents, 'occurred_on' => $entry->business_date->toDateString(),
            'origin_type' => 'commission', 'origin_id' => $entry->id, 'counterparty_id' => $counterparty,
            'chart_account_id' => ChartOfAccounts::id($chartKey),
            'description' => ($entry->amount_cents < 0 ? 'Estorno · ' : '').$nature->label().' · '.$entry->item_name,
        ]);
    }

    /** Estorno da comanda: a comissão (ou cota-parte) lançada volta no dia do estorno. */
    public function commissionReversed(CommissionEntry $original, string $eventKey): void
    {
        $entry = LedgerEntry::query()->where('event_key', "commission:{$original->id}")->first();
        if ($entry !== null) {
            $unit = Unit::query()->findOrFail($original->unit_id);
            $this->recorder->reverse($entry, $eventKey, 'Estorno · '.$entry->description, CarbonImmutable::now()->setTimezone($unit->timezone)->toDateString());
        }
    }

    // ───────────── Contas a pagar ─────────────

    /** Despesa por competência ao lançar (ou ao alterar: estorna a anterior e lança de novo). */
    public function billAccrued(Bill $bill): void
    {
        $this->billAccrualReversed($bill, 'Conta alterada');
        $category = FinanceCategory::from($bill->category);
        if ($category->group() === null) {
            return; // compra de estoque: fora do resultado (F9); só a saída de caixa ao pagar
        }
        $n = LedgerEntry::query()->where('origin_type', 'bill')->where('origin_id', $bill->id)->where('event_key', 'like', "bill:{$bill->id}:accrual:%")->whereNull('reversal_of')->count() + 1;
        $this->recorder->post($bill->unit, "bill:{$bill->id}:accrual:{$n}", LedgerNature::Expense, [
            'result_cents' => -$bill->amount_cents, 'occurred_on' => $bill->competence->toDateString(), 'competence' => $bill->competence->toDateString(),
            'due_on' => $bill->due_on->toDateString(), 'origin_type' => 'bill', 'origin_id' => $bill->id,
            'chart_account_id' => $bill->chart_account_id ?? ChartOfAccounts::id(ChartOfAccounts::forCategory($category)),
            'cost_center_id' => $bill->cost_center_id, 'counterparty_id' => $bill->counterparty_id,
            'description' => $bill->description,
        ]);
    }

    public function billAccrualReversed(Bill $bill, string $reason): void
    {
        foreach (FinancialRecorder::active('bill', $bill->id, "bill:{$bill->id}:accrual:") as $entry) {
            $this->recorder->reverse($entry, $entry->event_key.':reversal', "{$reason} · {$entry->description}");
        }
    }

    /**
     * Baixa: saída de caixa do valor pago; juros (pago a mais) ou desconto obtido (pago a menos)
     * em linha própria; vales descontados não saem de novo (já saíram como adiantamento).
     *
     * @param  iterable<ProfessionalConsumption>  $consumptions  consumo descontado no salário
     */
    public function billPaid(Bill $bill, iterable $consumptions = []): void
    {
        $unit = $bill->unit;
        $n = LedgerEntry::query()->where('origin_type', 'bill')->where('origin_id', $bill->id)->where('event_key', 'like', "bill:{$bill->id}:payment:%")->whereNull('reversal_of')->count() + 1;
        $paidOn = (string) $bill->paid_on?->toDateString();
        $stock = $bill->category === FinanceCategory::Stock->value;
        $this->recorder->post($unit, "bill:{$bill->id}:payment:{$n}", LedgerNature::BillPayment, [
            'cash_cents' => -(int) $bill->paid_cents, 'occurred_on' => $paidOn, 'settled_on' => $paidOn, 'due_on' => $bill->due_on->toDateString(),
            'origin_type' => 'bill', 'origin_id' => $bill->id, 'counterparty_id' => $bill->counterparty_id, 'cost_center_id' => $bill->cost_center_id,
            'financial_account_id' => $bill->paid_method === 'cash_drawer' ? FinancialAccounts::drawer($unit)->id : $bill->financial_account_id,
            'chart_account_id' => $stock ? ChartOfAccounts::id('nonresult.stock_purchase') : null,
            'description' => 'Pagamento · '.$bill->description,
        ]);
        $difference = (int) $bill->paid_cents + $bill->deductions_cents - $bill->amount_cents;
        if ($difference !== 0 && ! $stock) {
            $this->recorder->post($unit, "bill:{$bill->id}:difference:{$n}", $difference > 0 ? LedgerNature::FinancialExpense : LedgerNature::FinancialIncome, [
                'result_cents' => -$difference, 'occurred_on' => $paidOn, 'origin_type' => 'bill', 'origin_id' => $bill->id, 'counterparty_id' => $bill->counterparty_id,
                'description' => ($difference > 0 ? 'Juros/multa · ' : 'Desconto obtido · ').$bill->description,
            ]);
        }
        foreach ($consumptions as $consumption) {
            $this->consumptionSettled($consumption, "bill:{$bill->id}:{$n}");
        }
    }

    public function billUnpaid(Bill $bill, string $reason): void
    {
        foreach (FinancialRecorder::active('bill', $bill->id) as $entry) {
            if (str_contains($entry->event_key, ':payment:') || str_contains($entry->event_key, ':difference:')) {
                $this->recorder->reverse($entry, $entry->event_key.':reversal', "Baixa desfeita · {$reason}");
            }
        }
        foreach (LedgerEntry::query()->where('origin_type', 'consumption')->where('event_key', 'like', "consumption:%:bill:{$bill->id}:%")->whereNull('reversal_of')->get() as $entry) {
            $this->recorder->reverse($entry, $entry->event_key.':reversal', "Baixa desfeita · {$entry->description}");
        }
    }

    // ───────────── Equipe: vales, bônus, consumo, acertos ─────────────

    public function adjustment(ProfessionalAdjustment $a): void
    {
        $unit = Unit::query()->findOrFail($a->unit_id);
        $counterparty = Counterparty::query()->where('professional_id', $a->professional_id)->value('id');
        $date = $a->occurred_on->toDateString();
        if ($a->kind === ProfessionalAdjustment::ADVANCE) {
            $this->recorder->post($unit, "adjustment:{$a->id}", LedgerNature::Advance, [
                'cash_cents' => -$a->amount_cents, 'occurred_on' => $date, 'origin_type' => 'adjustment', 'origin_id' => $a->id, 'counterparty_id' => $counterparty,
                'financial_account_id' => $a->method === 'cash' ? FinancialAccounts::drawer($unit)->id : null, 'description' => 'Vale · '.$a->description,
            ]);
        } else {
            $this->recorder->post($unit, "adjustment:{$a->id}", LedgerNature::Bonus, [
                'result_cents' => -$a->amount_cents, 'occurred_on' => $date, 'origin_type' => 'adjustment', 'origin_id' => $a->id, 'counterparty_id' => $counterparty,
                'description' => 'Bônus · '.$a->description,
            ]);
        }
    }

    public function adjustmentCancelled(ProfessionalAdjustment $a, string $reason): void
    {
        foreach (FinancialRecorder::active('adjustment', $a->id) as $entry) {
            $this->recorder->reverse($entry, $entry->event_key.':reversal', "Cancelado · {$entry->description} · {$reason}");
        }
    }

    /** Consumo da equipe vira receita própria (linha separada) quando é acertado (salário ou acerto). */
    public function consumptionSettled(ProfessionalConsumption $c, string $via): void
    {
        if (! $c->charged || $c->total_cents <= 0) {
            return;
        }
        $unit = Unit::query()->findOrFail($c->unit_id);
        $this->recorder->post($unit, "consumption:{$c->id}:{$via}", LedgerNature::StaffConsumption, [
            'result_cents' => $c->total_cents, 'occurred_on' => CarbonImmutable::parse($c->business_date)->toDateString(),
            'origin_type' => 'consumption', 'origin_id' => $c->id,
            'counterparty_id' => Counterparty::query()->where('professional_id', $c->professional_id)->value('id'),
            'description' => 'Consumo da equipe · '.($c->quantity > 1 ? $c->quantity.'× ' : '').$c->product_name,
        ]);
    }

    /** Acerto com o profissional: só a saída do líquido; comissão e bônus já são custo da competência. */
    public function payout(CommissionPayout $p): void
    {
        $unit = Unit::query()->findOrFail($p->unit_id);
        if ($p->net_cents !== 0) {
            $this->recorder->post($unit, "payout:{$p->id}", LedgerNature::Payout, [
                'cash_cents' => -$p->net_cents, 'occurred_on' => $p->paid_on->toDateString(), 'origin_type' => 'payout', 'origin_id' => $p->id,
                'counterparty_id' => Counterparty::query()->where('professional_id', $p->professional_id)->value('id'),
                'financial_account_id' => $p->method === 'cash' ? FinancialAccounts::drawer($unit)->id : null,
                'description' => "Acerto nº {$p->number}",
            ]);
        }
        foreach (ProfessionalConsumption::query()->where('payout_id', $p->id)->get() as $c) {
            $this->consumptionSettled($c, "payout:{$p->id}");
        }
    }

    public function payoutCancelled(CommissionPayout $p, string $reason): void
    {
        foreach (FinancialRecorder::active('payout', $p->id) as $entry) {
            $this->recorder->reverse($entry, $entry->event_key.':reversal', "Acerto cancelado · {$reason}");
        }
        foreach (LedgerEntry::query()->where('origin_type', 'consumption')->where('event_key', 'like', "consumption:%:payout:{$p->id}")->whereNull('reversal_of')->get() as $entry) {
            $this->recorder->reverse($entry, $entry->event_key.':reversal', "Acerto cancelado · {$entry->description}");
        }
    }

    // ───────────── Contas a receber (1.24) ─────────────

    /** Taxa do cartão: custo na data da venda (competência da venda), gravada no recebível. */
    public function receivableFee(Receivable $r, string $saleDate): void
    {
        $this->recorder->post($r->unit()->firstOrFail(), "receivable:{$r->id}:fee", LedgerNature::CardFee, [
            'result_cents' => -$r->fee_cents, 'occurred_on' => $saleDate, 'origin_type' => 'receivable', 'origin_id' => $r->id,
            'description' => 'Taxa · '.$r->description,
        ]);
    }

    /** Entrada avulsa: receita na competência ao lançar. */
    public function receivableRevenue(Receivable $r): void
    {
        $key = match ($r->category) {
            'chair_rental' => 'revenue.chair_rental', 'equipment_sale' => 'revenue.equipment_sale', default => 'revenue.other',
        };
        $this->recorder->post($r->unit()->firstOrFail(), "receivable:{$r->id}:revenue", LedgerNature::OtherRevenue, [
            'result_cents' => $r->gross_cents, 'occurred_on' => $r->competence->toDateString(), 'competence' => $r->competence->toDateString(),
            'due_on' => $r->expected_on->toDateString(), 'origin_type' => 'receivable', 'origin_id' => $r->id, 'counterparty_id' => $r->counterparty_id,
            'chart_account_id' => ChartOfAccounts::id($key, $r->organization_id), 'description' => $r->description,
        ]);
    }

    /**
     * Recebimento confirmado: entra (ou sai, no estorno a descontar) o valor recebido; diferença
     * contra o líquido vira juros recebidos ou desconto concedido, salvo recebimento parcial.
     */
    public function receivableReceived(Receivable $r, int $n, bool $partial, ?string $financialAccountId = null): void
    {
        $unit = $r->unit()->firstOrFail();
        $on = (string) $r->received_on?->toDateString();
        $this->recorder->post($unit, "receivable:{$r->id}:receipt:{$n}", LedgerNature::ReceivableReceipt, [
            'cash_cents' => (int) $r->received_cents, 'occurred_on' => $on, 'settled_on' => $on, 'due_on' => $r->expected_on->toDateString(),
            'origin_type' => 'receivable', 'origin_id' => $r->id, 'counterparty_id' => $r->counterparty_id,
            'financial_account_id' => $financialAccountId ?? $r->financial_account_id, 'description' => 'Recebido · '.$r->description,
        ]);
        $difference = (int) $r->received_cents - $r->net_cents;
        if (! $partial && $difference !== 0 && $r->net_cents > 0) {
            $this->recorder->post($unit, "receivable:{$r->id}:difference:{$n}", $difference > 0 ? LedgerNature::FinancialIncome : LedgerNature::FinancialExpense, [
                'result_cents' => $difference, 'occurred_on' => $on, 'origin_type' => 'receivable', 'origin_id' => $r->id, 'counterparty_id' => $r->counterparty_id,
                'description' => ($difference > 0 ? 'Juros/multa recebidos · ' : 'Desconto concedido no recebimento · ').$r->description,
            ]);
        }
    }

    public function receivableUnreceived(Receivable $r, string $reason): void
    {
        foreach (FinancialRecorder::active('receivable', $r->id) as $entry) {
            if (str_contains($entry->event_key, ':receipt:') || str_contains($entry->event_key, ':difference:')) {
                $this->recorder->reverse($entry, $entry->event_key.':reversal', "Recebimento desfeito · {$reason}");
            }
        }
    }

    /**
     * Cancelamento: avulsa estorna a receita; cartão estorna a taxa; fiado cancelado sem estorno da
     * comanda é perda (a venda aconteceu e não será recebida).
     */
    public function receivableCancelled(Receivable $r, bool $writeOff): void
    {
        foreach (FinancialRecorder::active('receivable', $r->id) as $entry) {
            if (str_ends_with($entry->event_key, ':revenue') || str_ends_with($entry->event_key, ':fee')) {
                $this->recorder->reverse($entry, $entry->event_key.':reversal', 'Cancelado · '.$entry->description);
            }
        }
        if ($writeOff && $r->source === 'account' && $r->net_cents > 0) {
            $today = CarbonImmutable::now()->setTimezone($r->unit()->firstOrFail()->timezone)->toDateString();
            $this->recorder->post($r->unit()->firstOrFail(), "receivable:{$r->id}:writeoff", LedgerNature::Expense, [
                'result_cents' => -$r->net_cents, 'occurred_on' => $today, 'origin_type' => 'receivable', 'origin_id' => $r->id,
                'counterparty_id' => $r->counterparty_id, 'chart_account_id' => ChartOfAccounts::id('expense.bad_debt', $r->organization_id),
                'description' => 'Fiado não recebido · '.$r->description,
            ]);
        }
    }

    // ───────────── Caixa ─────────────

    /** Reforço e sangria avulsos movem a gaveta; sangria para pagar conta é lançada pela própria conta. */
    public function cashMovement(CashMovement $m, Unit $unit): void
    {
        $this->recorder->post($unit, "cash_movement:{$m->id}", LedgerNature::CashDrawer, [
            'cash_cents' => $m->kind === 'supply' ? $m->amount_cents : -$m->amount_cents, 'occurred_on' => $this->localDate($unit, $m->created_at),
            'origin_type' => 'cash_movement', 'origin_id' => $m->id, 'financial_account_id' => FinancialAccounts::drawer($unit)->id,
            'description' => ($m->kind === 'supply' ? 'Reforço · ' : 'Sangria · ').$m->reason,
        ]);
    }

    // ───────────── apoio ─────────────

    /** Quem paga (se identificado) ou o cliente atendido. */
    private function revenueCounterparty(Tab $tab): ?string
    {
        if ($tab->payer_counterparty_id !== null) {
            return $tab->payer_counterparty_id;
        }

        return $tab->client_id === null ? null : Counterparty::query()->where('client_id', $tab->client_id)->value('id');
    }

    /**
     * Custo gravado na venda: produto pelo custo unitário da baixa de estoque; serviço pelo material
     * da ficha técnica congelado no item. Sem custo cadastrado entra 0 (o DRE avisa, F30).
     *
     * @return array{0: int, 1: int}
     */
    private function costs(Tab $tab): array
    {
        $products = $supplies = 0;
        $productIds = $tab->items->where('kind', TabItem::PRODUCT)->pluck('id')->all();
        $moves = $productIds === [] ? collect() : StockMovement::query()->whereIn('tab_item_id', $productIds)
            ->whereIn('kind', [StockMovement::SALE, StockMovement::SALE_RETURN])->orderBy('created_at')->get(['tab_item_id', 'kind', 'quantity', 'unit_cost_cents']);
        foreach ($tab->items as $item) {
            if ($item->kind === TabItem::PRODUCT) {
                $mine = $moves->where('tab_item_id', $item->id);
                $sold = -(int) $mine->sum('quantity'); // venda baixa (negativo), devolução repõe
                $sale = $mine->firstWhere('kind', StockMovement::SALE);
                $unitCost = $sale === null ? 0 : (int) $sale->unit_cost_cents;
                $products += max(0, $sold) * $unitCost;
            } else {
                $supplies += (int) $item->material_cost_cents * $item->quantity;
            }
        }

        return [$products, $supplies];
    }

    private function localDate(Unit $unit, mixed $at): string
    {
        return CarbonImmutable::parse($at ?? now())->setTimezone($unit->timezone)->toDateString();
    }
}
