<?php

namespace App\Domain\Ledger;

use App\Models\Payment;

/**
 * Pagamento de comanda que não é dinheiro disponível agora (1.24): cartão com prazo/taxa e fiado
 * viram recebível; o caixa só registra quando a barbearia confirma o recebimento.
 */
class CashDeferral
{
    public function deferred(Payment $payment): bool
    {
        return false;
    }

    public function reversed(Payment $reversal): void {}
}
