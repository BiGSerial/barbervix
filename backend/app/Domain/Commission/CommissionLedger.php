<?php

namespace App\Domain\Commission;

use App\Models\CashSession;
use App\Models\CommissionEntry;
use App\Models\Tab;

/**
 * Lançamentos de comissão: nascem no pagamento (C10), são liberados no fechamento do caixa (C11) e
 * cancelados ou estornados no estorno do pagamento (C12). Sempre dentro da transação de quem chama.
 */
final class CommissionLedger
{
    public static function recordPayment(Tab $tab, CashSession $session): void
    {
        foreach (CommissionCalculator::forTab($tab) as $row) {
            $rule = $row['rule'];
            CommissionEntry::create([
                'unit_id' => $tab->unit_id, 'tab_id' => $tab->id, 'tab_item_id' => $row['item']->id,
                'professional_id' => $row['item']->professional_id, 'cash_session_id' => $session->id,
                'business_date' => $tab->business_date->toDateString(), 'item_name' => mb_substr($row['item']->name, 0, 80),
                'rule_id' => $rule?->id, 'rule_label' => $rule?->label() ?? 'Sem regra',
                'rule_type' => $rule?->type, 'percent_bp' => $rule?->percent_bp, 'rule_amount_cents' => $rule?->amount_cents,
                'base_cents' => $row['base_cents'], 'amount_cents' => $row['amount_cents'],
                'status' => CommissionEntry::EXPECTED, 'created_at' => now(),
            ]);
        }
    }

    public static function reversePayment(Tab $tab, CashSession $session): void
    {
        $entries = CommissionEntry::query()->where('tab_id', $tab->id)->whereNull('reversal_of')
            ->whereIn('status', [CommissionEntry::EXPECTED, CommissionEntry::RELEASED])
            ->whereNotIn('id', CommissionEntry::query()->whereNotNull('reversal_of')->select('reversal_of'))
            ->lockForUpdate()->get();
        foreach ($entries as $entry) {
            if ($entry->status === CommissionEntry::EXPECTED) {
                $entry->forceFill(['status' => CommissionEntry::CANCELLED])->save();

                continue;
            }
            CommissionEntry::create([
                ...$entry->only(['unit_id', 'tab_id', 'tab_item_id', 'professional_id', 'item_name', 'rule_id', 'rule_label', 'rule_type', 'percent_bp', 'rule_amount_cents']),
                'business_date' => $entry->business_date->toDateString(),
                'cash_session_id' => $session->id, 'base_cents' => -$entry->base_cents, 'amount_cents' => -$entry->amount_cents,
                'status' => CommissionEntry::EXPECTED, 'reversal_of' => $entry->id, 'created_at' => now(),
            ]);
        }
    }

    public static function release(CashSession $session): int
    {
        return CommissionEntry::query()->where('cash_session_id', $session->id)->where('status', CommissionEntry::EXPECTED)
            ->update(['status' => CommissionEntry::RELEASED, 'released_at' => now()]);
    }
}
