<?php

namespace App\Domain\Cash;

use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\Payment;
use App\Models\PaymentMethod;

/**
 * Esperado por forma num caixa (regra F14): pagamentos e estornos da forma; no dinheiro, mais o
 * fundo de troco e os reforços e menos as sangrias. O troco não entra: a parte em dinheiro já é líquida.
 */
final class CashLedger
{
    /**
     * @return list<array{method: PaymentMethod, payments_cents: int, expected_cents: int}>
     */
    public static function expected(CashSession $session): array
    {
        $methods = PaymentMethod::query()->where('unit_id', $session->unit_id)->orderBy('position')->orderBy('name')->get();
        $byMethod = Payment::query()->where('cash_session_id', $session->id)
            ->selectRaw('payment_method_id, sum(amount_cents) as total')->groupBy('payment_method_id')
            ->pluck('total', 'payment_method_id');
        $movements = CashMovement::query()->where('cash_session_id', $session->id)
            ->selectRaw("coalesce(sum(case when kind = 'supply' then amount_cents else -amount_cents end), 0) as net")->value('net');

        $out = [];
        foreach ($methods as $method) {
            if ($method->kind === 'account') {
                continue; // F25: fiado é venda, não dinheiro no caixa
            }
            $paid = (int) ($byMethod[$method->id] ?? 0);
            // Formas inativas só aparecem se foram usadas neste caixa (F13).
            if (! $method->active && ! $byMethod->has($method->id)) {
                continue;
            }
            $expected = $paid + ($method->kind === 'cash' ? $session->opening_cents + (int) $movements : 0);
            $out[] = ['method' => $method, 'payments_cents' => $paid, 'expected_cents' => $expected];
        }

        return $out;
    }

    public static function expectedCash(CashSession $session): int
    {
        foreach (self::expected($session) as $row) {
            if ($row['method']->kind === 'cash') {
                return $row['expected_cents'];
            }
        }

        return 0;
    }
}
