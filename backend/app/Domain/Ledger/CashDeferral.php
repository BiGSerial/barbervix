<?php

namespace App\Domain\Ledger;

use App\Domain\Receivables\ReceivableBook;
use App\Models\Payment;
use App\Models\Receivable;

/**
 * Pagamento de comanda que não é dinheiro disponível agora (1.24): cartão com prazo/taxa e fiado
 * viram a receber; o caixa só registra quando a barbearia confirma o recebimento.
 */
class CashDeferral
{
    public function deferred(Payment $payment): bool
    {
        return Receivable::query()->where('payment_id', $payment->id)->exists();
    }

    public function reversed(Payment $reversal, string $reason = 'Estorno'): void
    {
        app(ReceivableBook::class)->paymentReversed($reversal, $reason);
    }
}
