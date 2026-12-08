<?php

namespace App\Domain\Commission;

use App\Domain\Tabs\TabTotals;
use App\Models\CommissionRule;
use App\Models\Tab;
use App\Models\TabItem;
use Illuminate\Support\Collection;

/** Escolha da regra (C4, C5) e cálculo da comissão de cada item (C6–C8). */
final class CommissionCalculator
{
    /**
     * @return list<array{item: TabItem, rule: CommissionRule|null, base_cents: int, amount_cents: int}>
     */
    public static function forTab(Tab $tab): array
    {
        $totals = TabTotals::of($tab);
        $date = $tab->business_date->toDateString();
        $rules = CommissionRule::query()->with(['unit', 'professional', 'service'])
            ->whereDate('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $date))
            ->where(fn ($q) => $q->whereNull('unit_id')->orWhere('unit_id', $tab->unit_id))
            ->get();

        $result = [];
        foreach ($tab->items as $item) {
            if ($item->isProduct() || $item->professional_id === null) {
                continue; // produto não gera comissão nesta etapa (1.10, E14)
            }
            $rule = self::pick($rules, $item);
            $final = $totals->finalByItem[$item->id] ?? 0;
            $result[] = ['item' => $item, 'rule' => $rule] + self::compute($rule, $item, $final);
        }

        return $result;
    }

    /** @param  Collection<int, CommissionRule>  $rules */
    public static function pick(Collection $rules, TabItem $item): ?CommissionRule
    {
        return $rules
            ->filter(fn (CommissionRule $r) => ($r->professional_id === null || $r->professional_id === $item->professional_id)
                && ($r->service_id === null || $r->service_id === $item->service_id))
            ->sortByDesc(fn (CommissionRule $r) => sprintf('%d-%s', $r->specificity(), $r->valid_from->toDateString()))
            ->first();
    }

    /** @return array{base_cents: int, amount_cents: int} */
    public static function compute(?CommissionRule $rule, TabItem $item, int $finalCents): array
    {
        $base = $item->courtesy && $rule?->pays_courtesy ? $item->grossCents() : max(0, $finalCents);
        if ($rule === null || $base === 0) {
            return ['base_cents' => $base, 'amount_cents' => 0];
        }
        $amount = $rule->type === CommissionRule::PERCENT
            ? intdiv($base * (int) $rule->percent_bp + 5000, 10000) // meio centavo arredonda para cima (C7)
            : min($base, (int) $rule->amount_cents * $item->quantity);

        return ['base_cents' => $base, 'amount_cents' => $amount];
    }
}
