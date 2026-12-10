<?php

namespace App\Domain\Commission;

use App\Domain\Ledger\LedgerPostings;
use App\Models\CashSession;
use App\Models\CommissionEntry;
use App\Models\ProfessionalContract;
use App\Models\Tab;

/**
 * Lançamentos de comissão: nascem no pagamento (C10), são liberados no fechamento do caixa (C11) e
 * cancelados ou estornados no estorno do pagamento (C12). Sempre dentro da transação de quem chama.
 */
final class CommissionLedger
{
    public static function recordPayment(Tab $tab, CashSession $session): void
    {
        $contracts = [];
        foreach (CommissionCalculator::forTab($tab) as $row) {
            $rule = $row['rule'];
            $pid = (string) $row['item']->professional_id;
            $contracts[$pid] ??= ProfessionalContract::at($pid, $tab->business_date->toDateString()) ?? false; // 1.24c: vínculo do dia
            $contract = $contracts[$pid] ?: null;
            $entry = CommissionEntry::create([
                'unit_id' => $tab->unit_id, 'tab_id' => $tab->id, 'tab_item_id' => $row['item']->id,
                'professional_id' => $row['item']->professional_id, 'cash_session_id' => $session->id,
                'business_date' => $tab->business_date->toDateString(), 'item_name' => mb_substr($row['item']->name, 0, 80),
                'rule_id' => $rule?->id, 'rule_label' => $rule?->label() ?? 'Sem regra',
                'rule_type' => $rule?->type, 'percent_bp' => $rule?->percent_bp, 'rule_amount_cents' => $rule?->amount_cents,
                'base_cents' => $row['base_cents'], 'amount_cents' => $row['amount_cents'],
                'status' => CommissionEntry::EXPECTED, 'created_at' => now(),
                'contract_kind' => $contract?->kind, 'contract_regular' => $contract?->isRegular(),
            ]);
            app(LedgerPostings::class)->commission($entry); // 1.24b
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
                app(LedgerPostings::class)->commissionReversed($entry, "commission:{$entry->id}:cancelled");

                continue;
            }
            $negative = CommissionEntry::create([
                ...$entry->only(['unit_id', 'tab_id', 'tab_item_id', 'professional_id', 'item_name', 'rule_id', 'rule_label', 'rule_type', 'percent_bp', 'rule_amount_cents', 'contract_kind', 'contract_regular']),
                'business_date' => $entry->business_date->toDateString(),
                'cash_session_id' => $session->id, 'base_cents' => -$entry->base_cents, 'amount_cents' => -$entry->amount_cents,
                'status' => CommissionEntry::EXPECTED, 'reversal_of' => $entry->id, 'created_at' => now(),
            ]);
            app(LedgerPostings::class)->commissionReversed($entry, "commission:{$negative->id}");
        }
    }

    public static function release(CashSession $session): int
    {
        return CommissionEntry::query()->where('cash_session_id', $session->id)->where('status', CommissionEntry::EXPECTED)
            ->update(['status' => CommissionEntry::RELEASED, 'released_at' => now()]);
    }
}
