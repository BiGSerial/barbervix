<?php

namespace App\Domain\Receivables;

use App\Domain\Ledger\FinancialAccounts;
use App\Domain\Ledger\LedgerPostings;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Receivable;
use App\Models\Tab;
use App\Models\Unit;
use Carbon\CarbonImmutable;

/**
 * Nascimento e estorno dos a receber que vêm do caixa (1.24, F21, F22, F24). Sempre dentro da
 * transação do pagamento/estorno. Valores do momento ficam gravados (mudar a taxa depois não muda).
 */
final class ReceivableBook
{
    public function __construct(private readonly LedgerPostings $ledger) {}

    /** Pagamento em cartão com prazo/taxa ou fiado vira a receber. Outras formas: nada. */
    public function fromPayment(Payment $payment, Tab $tab, Unit $unit, PaymentMethod $method): ?Receivable
    {
        if (! $method->defersCash() || $payment->amount_cents <= 0) {
            return null;
        }
        $saleDate = CarbonImmutable::parse($payment->created_at)->setTimezone($unit->timezone)->toDateString();
        $account = $method->kind === 'account';
        $fee = $account ? 0 : (int) round($payment->amount_cents * $method->fee_bp / 10000, 0, PHP_ROUND_HALF_UP);
        $receivable = Receivable::create([
            'unit_id' => $unit->id, 'source' => $account ? 'account' : 'card', 'status' => Receivable::PENDING,
            'description' => ($account ? 'Fiado' : $method->name).' · comanda #'.$tab->number,
            'gross_cents' => $payment->amount_cents, 'fee_cents' => $fee, 'net_cents' => $payment->amount_cents - $fee, 'fee_bp' => $account ? 0 : $method->fee_bp,
            'competence' => CarbonImmutable::parse($tab->business_date)->startOfMonth()->toDateString(),
            'expected_on' => $account ? (string) $payment->due_on?->toDateString() : CarbonImmutable::parse($saleDate)->addDays($method->settle_days)->toDateString(),
            'payment_id' => $payment->id, 'tab_id' => $tab->id, 'client_id' => $tab->client_id,
            'counterparty_id' => $tab->payer_counterparty_id, 'payment_method_id' => $method->id,
            'financial_account_id' => FinancialAccounts::forMethod($unit, $method, $method->kind),
            'created_by' => auth()->id(),
        ]);
        $this->ledger->receivableFee($receivable, $saleDate);

        return $receivable;
    }

    /** F22: estorno do pagamento cancela o pendente; o já recebido vira "estorno a descontar". */
    public function paymentReversed(Payment $reversal, string $reason): void
    {
        $original = Receivable::query()->where('payment_id', $reversal->reversal_of)->lockForUpdate()->first();
        if ($original === null) {
            return;
        }
        $today = CarbonImmutable::now()->setTimezone($original->unit->timezone)->toDateString();
        if ($original->status === Receivable::PENDING) {
            $original->forceFill(['status' => Receivable::CANCELLED, 'cancel_reason' => mb_substr('Estorno da comanda: '.$reason, 0, 200)])->save();
            $this->ledger->receivableCancelled($original, writeOff: false);

            return;
        }
        if ($original->status === Receivable::RECEIVED) {
            Receivable::create([
                'unit_id' => $original->unit_id, 'source' => $original->source, 'status' => Receivable::PENDING,
                'description' => 'Estorno a descontar · '.$original->description,
                'gross_cents' => -$original->gross_cents, 'fee_cents' => 0, 'net_cents' => -$original->gross_cents,
                'competence' => CarbonImmutable::parse($today)->startOfMonth()->toDateString(), 'expected_on' => $today,
                'payment_id' => $reversal->id, 'tab_id' => $original->tab_id, 'client_id' => $original->client_id, 'counterparty_id' => $original->counterparty_id,
                'payment_method_id' => $original->payment_method_id, 'financial_account_id' => $original->financial_account_id,
                'reversal_of' => $original->id, 'note' => mb_substr($reason, 0, 200), 'created_by' => auth()->id(),
            ]);
        }
    }
}
